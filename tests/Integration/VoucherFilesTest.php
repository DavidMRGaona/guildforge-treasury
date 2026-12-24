<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\PrivateFiles\DTOs\StoredPrivateFileDTO;
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRefusal;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\VoucherDraftDTO;
use Modules\Treasury\Application\Services\VoucherFilesInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Exceptions\VoucherFileRefusedException;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Media\VoucherMediaSource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\PrivateFiles\InMemoryPrivateFileStore;

/**
 * The files of the vouchers: none is left alone in the store, and none goes while a voucher names it
 */
final class VoucherFilesTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $bank = $this->anAccount();
        $this->firstYear('2026-01-01', $this->opening([$bank->id => 100_000]));
    }

    public function test_a_new_file_is_stored_clean_and_kept_with_its_voucher(): void
    {
        $entry = $this->anEntry();

        $this->save($entry, [new VoucherDraftDTO(null, null, 'F-1', upload: $this->jpegFixture())]);

        $file = $this->vouchersOf($entry)->vouchers[0]->file;
        $this->assertInstanceOf(VoucherFile::class, $file);
        $this->assertSame([$file->path], array_keys($this->store()->files));
        $this->assertSame(PrivateFileKind::Jpeg, $file->kind);
        $this->assertSame(strlen($this->store()->files[$file->path]['contents']), $file->bytes);
        $this->assertNoImageMetadata($this->store()->files[$file->path]['contents']);
        $this->assertSame(['voucher_file 1: - → jpeg '.$file->bytes, 'voucher_document_number 1: - → F-1'], $this->toldOf($entry));
    }

    public function test_nothing_is_left_in_the_store_when_the_entry_is_not_saved(): void
    {
        $drafts = [new VoucherDraftDTO(null, null, upload: $this->pdfFixture()), new VoucherDraftDTO(null, 'https://example.com', upload: $this->pdfFixture())];

        try {
            app(VoucherFilesInterface::class)->storing($drafts, function (VoucherList $vouchers): never {
                $this->assertCount(2, $this->store()->files);
                $this->assertCount(2, $vouchers->filesNotIn(new VoucherList));

                throw new RuntimeException('Not saved');
            });
        } catch (RuntimeException $failure) {
            $this->assertSame('Not saved', $failure->getMessage());
        }

        $this->assertSame([], $this->store()->files);
    }

    public function test_one_the_store_refuses_takes_back_those_before_it(): void
    {
        $drafts = [new VoucherDraftDTO(null, null, upload: $this->pdfFixture()), new VoucherDraftDTO(null, null, upload: $this->fixture('a,b,c'))];

        try {
            app(VoucherFilesInterface::class)->storing($drafts, fn (): never => $this->fail('Written without one of its files'));
        } catch (VoucherFileRefusedException $refused) {
            $this->assertSame(1, $refused->place);
            $this->assertInstanceOf(PrivateFileRefusedException::class, $refused->cause);
            $this->assertSame(PrivateFileRefusal::KindNotAccepted, $refused->cause->reason);
        }

        $this->assertSame([], $this->store()->files);
    }

    public function test_only_a_few_new_ones_are_stored_in_one_go(): void
    {
        $draft = new VoucherDraftDTO(null, null, upload: $this->pdfFixture());

        try {
            app(VoucherFilesInterface::class)->storing(array_fill(0, VoucherFilesInterface::MAX_NEW + 1, $draft), fn (): never => $this->fail('Written with too many files'));
        } catch (VoucherFileRefusedException $refused) {
            $this->assertNull($refused->place);
        }

        $this->assertSame([], $this->store()->files);
        $this->assertCount(VoucherFilesInterface::MAX_NEW, app(VoucherFilesInterface::class)->storing(array_fill(0, VoucherFilesInterface::MAX_NEW, $draft), static fn (VoucherList $vouchers): array => $vouchers->vouchers));
    }

    public function test_a_file_goes_when_it_is_changed_for_another_taken_out_or_its_voucher_deleted(): void
    {
        [$changed, $removed, $deleted, $kept] = [$this->aFile(), $this->aFile(), $this->aFile(), $this->aFile()];
        $entry = $this->anEntry(vouchers: array_map(static fn (VoucherFile $file): Voucher => new Voucher(null, 'https://example.com', file: $file), [$changed, $removed, $deleted, $kept]));
        [$one, $two, , $four] = $this->vouchersOf($entry)->vouchers;

        $this->save($entry, [
            new VoucherDraftDTO($one->id, null, file: $one->file, upload: $this->pdfFixture()),
            new VoucherDraftDTO($two->id, 'https://example.com'),
            new VoucherDraftDTO($four->id, null, 'F-4', file: $four->file),
        ]);

        $this->assertSame([$changed->path, $removed->path, $deleted->path], $this->store()->released);
        $this->assertSame($kept->path, $this->vouchersOf($entry)->vouchers[2]->file?->path);
        $this->assertCount(2, $this->store()->files);
    }

    /**
     * The first one is lost for ever: the history says so though both read the same
     */
    public function test_one_changed_for_another_just_like_it_is_told(): void
    {
        [$first, $second] = [$this->aFile('%PDF-1.4 uno'), $this->aFile('%PDF-1.4 dos')];
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, file: $first)]);
        $voucher = $this->vouchersOf($entry)->vouchers[0];

        $this->save($entry, [new VoucherDraftDTO($voucher->id, null, file: $second)]);

        $this->assertSame([$first->path], $this->store()->released);
        $this->assertSame(['voucher_file 1: pdf '.$first->bytes.' → pdf '.$first->bytes.' other'], $this->toldOf($entry));
        $this->assertStringNotContainsString($second->path, (string) TreasuryChangeModel::query()->get()->toJson());
    }

    /**
     * The real store deletes nothing until the change is committed, so what lets go of a file has to
     * be inside it
     */
    public function test_the_file_stays_when_the_change_fails_after_letting_go_of_it(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(vouchers: [new Voucher(null, 'https://example.com', file: $file)]);
        $voucher = $this->vouchersOf($entry)->vouchers[0];
        $store = $this->store();
        $this->app->instance(PrivateFileStoreInterface::class, new readonly class($store) implements PrivateFileStoreInterface
        {
            public function __construct(private InMemoryPrivateFileStore $store) {}

            public function store(string $localPath, string $folder, array $accepted, int $maxBytes): StoredPrivateFileDTO
            {
                return $this->store->store($localPath, $folder, $accepted, $maxBytes);
            }

            public function open(string $path): StreamInterface
            {
                return $this->store->open($path);
            }

            public function release(string $path): void
            {
                DB::afterCommit(fn () => $this->store->release($path));
            }
        });
        $changes = app(ChangeLogInterface::class);
        $this->app->instance(ChangeLogInterface::class, new class implements ChangeLogInterface
        {
            public function add(ChangeSubject $subject, string $subjectId, ChangeAction $action, array $changes, ?string $actorId): void
            {
                throw new RuntimeException('Not recorded');
            }
        });
        $drafts = [new VoucherDraftDTO($voucher->id, 'https://example.com')];

        $this->assertThrows(fn () => $this->save($entry, $drafts), RuntimeException::class);
        $this->assertSame([], $store->released);
        $this->assertSame($file->path, $this->vouchersOf($entry)->vouchers[0]->file?->path);

        $this->app->instance(ChangeLogInterface::class, $changes);
        $this->save($entry, $drafts);
        $this->assertSame([$file->path], $store->released);
    }

    public function test_the_files_of_a_deleted_entry_go_with_it(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, file: $file)]);

        $this->deleteEntry($entry->id);

        $this->assertSame([$file->path], $this->store()->released);
        $this->assertContains('voucher_file 1: pdf '.$file->bytes.' → -', $this->toldOf($entry));
        $this->assertStringNotContainsString($file->path, (string) TreasuryChangeModel::query()->get()->toJson());
    }

    public function test_while_impersonating_none_is_stored_and_none_goes(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, file: $file)]);
        $this->impersonating();

        try {
            app(VoucherFilesInterface::class)->storing([new VoucherDraftDTO(null, null, upload: $this->pdfFixture())], fn (): never => $this->fail('Stored while impersonating'));
        } catch (VoucherFileRefusedException $refused) {
            $this->assertInstanceOf(PrivateFileRefusedException::class, $refused->cause);
            $this->assertSame(PrivateFileRefusal::Impersonating, $refused->cause->reason);
        }

        // The whole request is undone, so the entry is there again with its file
        $this->deleteEntry($entry->id);
        $this->assertSame([], $this->store()->released);
        $this->assertArrayHasKey($file->path, $this->store()->files);
    }

    public function test_the_media_library_knows_which_are_used_and_not_of_what(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(concept: 'Recibo de Ana', vouchers: [new Voucher(null, null, file: $file), new Voucher(null, 'https://example.com')]);
        $source = app(MediaSourceRegistryInterface::class)->claimingSource(new MediaFileId($file->path));

        $this->assertInstanceOf(VoucherMediaSource::class, $source);
        $this->assertTrue($source->usesFile(new MediaFileId($file->path)));
        $usages = iterator_to_array($source->usages(), false);
        $this->assertSame([['Justificante de una entrada', $file->path]], array_map(static fn ($usage): array => [$usage->title, $usage->storedPath], $usages));

        $this->deleteEntry($entry->id);
        $this->assertFalse($source->usesFile(new MediaFileId($file->path)));
        $this->assertSame(0, TreasuryVoucherModel::query()->count());
    }

    /**
     * Its entry is not in the ledger: the library leads to where it is seen meanwhile
     */
    public function test_the_media_library_leads_to_one_that_waits_with_its_payment(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, file: $file)]);
        TreasuryPaymentSourceModel::query()->create(['type' => 'club.cuota', 'label' => 'Cuotas']);
        $payment = TreasuryPaymentModel::query()->create(['source_type' => 'club.cuota', 'source_id' => '1', 'state' => 'before_start']);
        TreasuryVoucherModel::query()->update(['entry_id' => null, 'payment_id' => $payment->id, 'left_entry_id' => $entry->id]);
        $this->registerOnAdminPanel([TreasuryEntryResource::class]);
        $source = app(VoucherMediaSource::class);
        $urlFor = static fn (UserModel $user): ?string => $source->editUrl(TreasuryVoucherModel::query()->sole()->id, $user);

        $this->assertSame(TreasuryEntryResource::getUrl('payments'), $urlFor($this->userWith(TreasuryPermissions::VIEW_ANY)));
        $this->assertNull($urlFor($this->userWith()));
    }

    /**
     * @param  list<VoucherDraftDTO>  $drafts
     */
    private function save(Entry $entry, array $drafts): void
    {
        $vouchers = app(VoucherServiceInterface::class);
        $read = $vouchers->of($entry->id)->fingerprint();

        app(VoucherFilesInterface::class)->storing($drafts, static function (VoucherList $list) use ($vouchers, $entry, $read): void {
            $vouchers->save($entry->id, $list, $read, null);
        });
    }

    private function vouchersOf(Entry $entry): VoucherList
    {
        return app(VoucherServiceInterface::class)->of($entry->id);
    }

    /**
     * What its latest change says
     *
     * @return list<string>
     */
    private function toldOf(Entry $entry): array
    {
        $history = $this->history(ChangeSubject::Entry, $entry->id);

        return array_last($history)[2] ?? [];
    }
}
