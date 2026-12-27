<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\Archives;

use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\DTOs\VoucherArchiveFileDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Domain\Archives\VoucherArchiveRules;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\VoucherArchiveRefusal;
use Modules\Treasury\Domain\Enums\VoucherArchiveStatus;
use Modules\Treasury\Domain\Exceptions\VoucherArchiveRefusedException;
use Modules\Treasury\Domain\Exceptions\VoucherFilesUnreadableException;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Infrastructure\Archives\VoucherArchivePreparation;
use Modules\Treasury\Infrastructure\Export\ExportFailedException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherArchiveModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Modules\Treasury\Jobs\BuildVoucherArchiveJob;
use Modules\Treasury\Jobs\PruneVoucherArchivesJob;
use Modules\Treasury\Notifications\VoucherArchiveNotification;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\KeepsVoucherArchives;
use Modules\Treasury\Tests\Support\ReadsExports;
use Modules\Treasury\Tests\Support\SpendsGrants;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The ZIP of the vouchers of a grant: prepared whole or not at all, and gone as soon as it is not what
 * the ledger says
 */
final class VoucherArchivesTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use KeepsVoucherArchives;
    use ReadsExports;
    use SpendsGrants;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Grant $grant;

    private Entry $entry;

    private UserModel $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        Notification::fake();
        $this->firstYear();
        $this->grant = $this->aGrant();
        $this->entry = $this->spent($this->grant, 1_000, concept: 'Dados de Ana García', vouchers: [$this->withFile('F-1', contents: '%PDF-1.4 uno'), $this->withFile('F-2', PrivateFileKind::Png, 'dos')]);
        $this->user = $this->userWith(TreasuryPermissions::VIEW_ANY);
    }

    public function test_it_has_every_file_and_the_list(): void
    {
        $this->request();

        $files = $this->unpacked($this->bytes());

        $this->assertSame(['Relación de justificantes.xlsx', '001 2026-03-01 Dados de Ana García F-1.pdf', '002 2026-03-01 Dados de Ana García F-2.png'], array_keys($files));
        $this->assertSame(['%PDF-1.4 uno', 'dos'], array_slice(array_values($files), 1));
        $this->assertCount(4, $this->workbook($files['Relación de justificantes.xlsx'])['Justificantes']);
        $this->assertSame('Justificantes Ayuntamiento · 2026/14', $this->titleOf($files['Relación de justificantes.xlsx']));
        Notification::assertSentToTimes($this->user, VoucherArchiveNotification::class, 1);
    }

    /**
     * Nobody but the server enters its folder, its name says nothing and nothing else is left there
     */
    public function test_it_is_kept_apart_under_a_name_that_says_nothing(): void
    {
        $this->request();

        $archive = $this->archive();
        $this->assertSame([$archive->file], $this->archiveFiles());
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}\.zip$/', (string) $archive->file);
        $this->assertSame([0700, 0600], [fileperms($this->archiveFolder()) & 0777, fileperms($this->archiveFolder().'/'.$archive->file) & 0777]);
        $this->assertStringNotContainsString((string) $this->user->id, json_encode($archive->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function test_it_is_there_for_three_days(): void
    {
        $this->request();

        $this->travelTo('2026-06-18 09:59:00');
        $this->assertInstanceOf(VoucherArchiveFileDTO::class, $this->opened());
        $this->travelTo('2026-06-18 10:00:01');
        $this->assertNotInstanceOf(VoucherArchiveFileDTO::class, $this->opened());
        $this->assertSame([], $this->archiveFiles());
        $this->assertDatabaseCount('treasury_voucher_archives', 0);
    }

    public function test_the_cleaning_takes_what_is_over_and_what_was_left_behind(): void
    {
        $this->request();
        $good = $this->archive()->file;
        $lost = $this->archiveFolder().'/'.Str::random(40).'.zip';
        $work = $this->archiveFolder().'/.work-abc';
        file_put_contents($lost, 'x');
        mkdir($work);
        file_put_contents($work.'/0', 'x');
        // The clock of the disk is the real one
        $old = now()->subMinutes(VoucherArchiveRules::ORPHAN_AFTER_MINUTES + 1)->getTimestamp();
        touch($lost, $old);
        touch($work, $old);
        touch($this->archiveFolder().'/'.$good, $old);

        (new PruneVoucherArchivesJob)->handle(app(VoucherArchivesInterface::class));
        $this->assertSame([$good], $this->archiveFiles());

        $this->travel(3)->days();
        (new PruneVoucherArchivesJob)->handle(app(VoucherArchivesInterface::class));
        $this->assertSame([], $this->archiveFiles());
        $this->assertDatabaseCount('treasury_voucher_archives', 0);
    }

    public function test_one_nobody_finished_is_given_up_and_another_can_be_asked_for(): void
    {
        Queue::fake();
        $this->request();
        $this->travel(VoucherArchiveRules::ABANDONED_AFTER_HOURS)->hours();
        app(VoucherArchivesInterface::class)->prune();
        $this->assertSame(VoucherArchiveStatus::Failed, $this->archive()->status);
        $lost = $this->archive()->id;

        $this->request();

        $this->assertSame(VoucherArchiveStatus::Pending, $this->archive()->status);
        Queue::assertPushedTimes(BuildVoucherArchiveJob::class, 2);
        // The first, if it ever runs, does nothing
        app(VoucherArchivePreparation::class)->prepare($lost, null);
        $this->assertSame([VoucherArchiveStatus::Pending, []], [$this->archive()->status, $this->archiveFiles()]);
    }

    /**
     * Who asked is only known by its job: it tells them when it runs at last
     */
    public function test_one_given_up_is_told_when_its_job_runs_at_last(): void
    {
        Queue::fake();
        $this->request();
        $this->giveUpNow();
        Notification::assertNothingSent();

        $this->prepare();

        Notification::assertSentToTimes($this->user, VoucherArchiveNotification::class, 1);
        $this->assertSame([VoucherArchiveStatus::Failed, []], [$this->archive()->status, $this->archiveFiles()]);
    }

    public function test_one_given_up_while_it_was_being_prepared_is_told_once(): void
    {
        Queue::fake();
        $this->request();
        $this->whenFirstRead($this->giveUpNow(...));
        $this->prepare();
        Notification::assertSentToTimes($this->user, VoucherArchiveNotification::class, 1);
        $this->assertSame([VoucherArchiveStatus::Failed, []], [$this->archive()->status, $this->archiveFiles()]);
    }

    public function test_one_given_up_during_its_last_attempt_is_told_too(): void
    {
        Queue::fake();
        $this->request();
        $this->giveUpNow();

        (new BuildVoucherArchiveJob($this->archive()->id, (string) $this->user->id))->failed(new RuntimeException('x'));

        Notification::assertSentToTimes($this->user, VoucherArchiveNotification::class, 1);
    }

    /**
     * Two people ask for the first one at the same time
     */
    public function test_when_somebody_else_asks_at_the_same_time_theirs_is_prepared(): void
    {
        Queue::fake();
        $theirs = Str::uuid7()->toString();
        TreasuryVoucherArchiveModel::creating(function () use ($theirs): void {
            DB::table('treasury_voucher_archives')->insertOrIgnore(['id' => $theirs, 'grant_id' => $this->grant->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->assertNotInstanceOf(VoucherArchiveRefusal::class, $this->refused());

        Queue::assertNothingPushed();
    }

    /**
     * An expense of an approved year is not changed but undone by another entry
     */
    public function test_it_goes_when_an_expense_is_reversed(): void
    {
        $this->travelTo('2027-06-15 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved(app(FiscalYearRepositoryInterface::class)->find($this->entry->fiscalYearId) ?? $this->fail());
        $this->request();
        $this->assertCount(1, $this->archiveFiles());

        $this->reverse($this->entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-03-01'), Money::fromCents(400), 'Una parte', 'Devuelto'));

        $this->assertSame([], $this->archiveFiles());
        $this->assertDatabaseCount('treasury_voucher_archives', 0);
    }

    public function test_asking_twice_prepares_one(): void
    {
        Queue::fake();
        $this->request();
        $this->request();
        Queue::assertPushedTimes(BuildVoucherArchiveJob::class, 1);

        $this->prepare();
        $this->request();
        Queue::assertPushedTimes(BuildVoucherArchiveJob::class, 1);
    }

    /**
     * What was taken out of the ledger does not live on in a copy
     *
     * @param  Closure(self): mixed  $change
     */
    #[DataProvider('changes')]
    public function test_it_goes_as_soon_as_what_is_in_it_changes(Closure $change): void
    {
        $this->request();
        $this->assertCount(1, $this->archiveFiles());

        $change($this);

        $this->assertSame([], $this->archiveFiles());
        $this->assertDatabaseCount('treasury_voucher_archives', 0);
    }

    /**
     * @return array<string, array{Closure(self): mixed}>
     */
    public static function changes(): array
    {
        return [
            'a name taken out' => [static function (self $test): void {
                $name = SearchedName::fromString('Ana García');
                app(NameRemovalInterface::class)->remove($name, array_map(static fn (NameMatchDTO $match): string => $match->key(), app(NameSearchInterface::class)->find([$name])), null);
            }],
            'a voucher taken out' => [static fn (self $test) => $test->replaceVouchers($test->entry->id, [TreasuryVoucherModel::query()->orderBy('sort')->firstOrFail()->voucher()])],
            'another file in its place' => [static fn (self $test) => $test->replaceVouchers($test->entry->id, [$test->withFile('F-1'), $test->withFile('F-2')])],
            'another concept' => [static fn (self $test): Entry => $test->editEntry($test->entry->id, $test->spending($test->grant, 1_000, 1_000, 'Dados'))],
            'not of the grant any more' => [static fn (self $test): Entry => $test->editEntry($test->entry->id, $test->spending($test->grant, 1_000, 0, 'Dados de Ana García'))],
            'an entry deleted' => [static fn (self $test) => $test->deleteEntry($test->entry->id)],
            'another expense' => [static fn (self $test): Entry => $test->spent($test->grant, 500)],
            'the grant with another name' => [static fn (self $test) => $test->editGrant($test->grant->id, $test->grantData($test->grant->activityId, data: ['granter' => 'Diputación']))],
            'a category with another name' => [static fn (self $test) => $test->editCategory($test->usual('Premios en especie'), new CategoryDataDTO('Premios', CategoryType::Expense, ModelLine::OtherCosts, isPrize: true))],
        ];
    }

    public function test_it_stays_while_what_changes_is_not_in_it(): void
    {
        $this->request();

        $this->anEntry(concept: 'De otra cosa', vouchers: [$this->withFile()]);
        $this->spent($this->grant, 1_000, 0, 'De ninguna');
        $this->editGrant($this->grant->id, $this->grantData($this->grant->activityId, data: ['notes' => 'Una nota']));

        $this->assertInstanceOf(VoucherArchiveFileDTO::class, $this->opened());
    }

    /**
     * Whatever was not seen when it changed is seen when it is asked for
     */
    public function test_one_that_is_out_of_date_is_never_handed_over(): void
    {
        $this->request();
        DB::table('treasury_entries')->where('id', $this->entry->id)->update(['concept' => 'Otro']);

        $this->assertNull($this->standing());
        $this->assertNotInstanceOf(VoucherArchiveFileDTO::class, $this->opened());
        $this->assertSame([], $this->archiveFiles());
    }

    /**
     * Changed while its files were being read: it is prepared again, with what there is now
     */
    public function test_what_changes_meanwhile_is_in_it(): void
    {
        $this->whenFirstRead(function (): void {
            $this->editEntry($this->entry->id, $this->spending($this->grant, 1_000, 1_000, 'Dados'));
        });

        $this->request();

        $this->assertSame(['001 2026-03-01 Dados F-1.pdf', '002 2026-03-01 Dados F-2.png'], array_slice(array_keys($this->unpacked($this->bytes())), 1));
        $this->assertCount(1, $this->archiveFiles());
    }

    public function test_a_file_that_cannot_be_read_leaves_no_zip_and_is_told(): void
    {
        $lost = TreasuryVoucherModel::query()->where('document_number', 'F-2')->sole();
        unset($this->store()->files[(string) $lost->file_path]);

        $this->request();

        $this->assertSame([VoucherArchiveStatus::Failed, [$lost->id], false], [$this->archive()->status, $this->archive()->unreadable, $this->archive()->is_store_down]);
        $this->assertSame([], $this->archiveFiles());
        Notification::assertSentToTimes($this->user, VoucherArchiveNotification::class, 1);
    }

    /**
     * Cut short on the way, a file still opens: only its size tells
     */
    public function test_a_file_that_does_not_come_whole_is_one_that_cannot_be_read(): void
    {
        $path = (string) TreasuryVoucherModel::query()->where('document_number', 'F-1')->value('file_path');
        $this->store()->files[$path]['contents'] = '%PDF';

        $this->request();

        $this->assertSame(VoucherArchiveStatus::Failed, $this->archive()->status);
        $this->assertCount(1, $this->archive()->unreadable ?? []);
    }

    public function test_a_store_that_does_not_answer_is_not_asked_for_every_file(): void
    {
        $this->spent($this->grant, 1_000, vouchers: [$this->withFile(), $this->withFile(), $this->withFile()]);
        $this->store()->unavailable = true;

        $this->request();

        $this->assertTrue($this->archive()->is_store_down);
        $this->assertCount(VoucherArchiveRules::STORE_IS_DOWN_AFTER, $this->archive()->unreadable ?? []);
    }

    /**
     * Neither the log, the failed jobs nor «Errores» learn of whom the vouchers are
     */
    public function test_a_failure_says_nothing_of_what_is_in_it(): void
    {
        Queue::fake();
        $this->request();
        $accounts = $this->createStub(GrantAccountInterface::class);
        $accounts->method('of')->willThrowException(new RuntimeException('Dados de Ana García'));
        $this->app->instance(GrantAccountInterface::class, $accounts);

        try {
            $this->prepare();
            $this->fail('It was prepared');
        } catch (ExportFailedException $failure) {
            $this->assertStringNotContainsString('Ana', $failure->getMessage());
            $this->assertNotInstanceOf(\Throwable::class, $failure->getPrevious());
        }
        // It is tried again before it is given up
        $this->assertSame(VoucherArchiveStatus::Pending, $this->archive()->status);
        $this->assertSame([3, [60, 300]], [(new BuildVoucherArchiveJob('', null))->tries, (new BuildVoucherArchiveJob('', null))->backoff()]);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), (new BuildVoucherArchiveJob('', null))->timeout);
        $this->assertStringNotContainsString('Ana', (new VoucherFilesUnreadableException(['id'], false))->getMessage());
    }

    public function test_the_log_has_only_ids(): void
    {
        $log = Log::spy();
        $this->request();
        $this->opened();

        $log->shouldHaveReceived('info')->times(3)->withArgs(static fn (string $message, array $context): bool => array_diff(array_keys($context), ['actor_id', 'grant_id', 'archive_id']) === []
            && array_all($context, static fn (mixed $value): bool => Str::isUuid($value)));
    }

    public function test_nothing_is_prepared_without_files_or_with_too_many(): void
    {
        $this->replaceVouchers($this->entry->id, [new Voucher(null, 'https://example.com')]);
        $this->assertSame(VoucherArchiveRefusal::Nothing, $this->refused());

        $this->replaceVouchers($this->entry->id, [$this->withFile()]);
        TreasuryVoucherModel::query()->update(['file_bytes' => VoucherArchiveRules::MAX_BYTES]);
        $this->request();
        $this->travel(4)->days();
        TreasuryVoucherModel::query()->update(['file_bytes' => VoucherArchiveRules::MAX_BYTES + 1]);
        $this->assertSame(VoucherArchiveRefusal::TooBig, $this->refused());
    }

    /**
     * Reading does not write: it is handed over, but neither prepared nor deleted
     */
    public function test_while_impersonating_nothing_is_written(): void
    {
        $this->request();
        $this->impersonating();

        $this->assertSame(VoucherArchiveRefusal::Impersonating, $this->refused());
        $this->assertInstanceOf(VoucherArchiveFileDTO::class, $this->opened());

        DB::table('treasury_entries')->where('id', $this->entry->id)->update(['concept' => 'Otro']);
        $this->assertNotInstanceOf(VoucherArchiveFileDTO::class, $this->opened());
        $this->assertCount(1, $this->archiveFiles());
    }

    /**
     * The account of the request is the one impersonated, who downloads nothing
     */
    public function test_a_download_while_impersonating_is_of_whoever_impersonates(): void
    {
        $this->request();
        $by = $this->userWith();
        $this->impersonating(by: $by);
        $log = Log::spy();

        $this->assertInstanceOf(VoucherArchiveFileDTO::class, $this->opened());

        $log->shouldHaveReceived('info')->once()->withArgs(static fn (string $message, array $context): bool => $context['actor_id'] === (string) $by->id);
    }

    public function test_it_is_not_asked_for_when_it_cannot_be_queued(): void
    {
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('No queue'));

        $this->assertSame(VoucherArchiveRefusal::NotQueued, $this->refused());
        $this->assertSame(VoucherArchiveStatus::Failed, $this->archive()->status);
    }

    private function request(): void
    {
        try {
            app(VoucherArchivesInterface::class)->request($this->grant->id, (string) $this->user->id);
        } catch (VoucherFilesUnreadableException) {
            $this->fail('The queue of the tests runs the jobs at once: its failure was told already');
        }
    }

    private function prepare(): void
    {
        app(VoucherArchivePreparation::class)->prepare($this->archive()->id, (string) $this->user->id);
    }

    /**
     * As the cleaning does with one nobody finished in its time
     */
    private function giveUpNow(): void
    {
        DB::table('treasury_voucher_archives')->update(['created_at' => now()->subHours(VoucherArchiveRules::ABANDONED_AFTER_HOURS)]);
        app(VoucherArchivesInterface::class)->prune();
    }

    private function refused(): ?VoucherArchiveRefusal
    {
        try {
            app(VoucherArchivesInterface::class)->request($this->grant->id, null);
        } catch (VoucherArchiveRefusedException $refused) {
            return $refused->reason;
        }

        return null;
    }

    /**
     * @phpstan-impure
     */
    private function opened(): ?VoucherArchiveFileDTO
    {
        return app(VoucherArchivesInterface::class)->open($this->grant->id, (string) $this->user->id);
    }

    private function bytes(): string
    {
        $file = $this->opened() ?? $this->fail('There is no ZIP');
        $bytes = (string) stream_get_contents($file->stream);
        $this->assertSame($file->bytes, strlen($bytes));

        return $bytes;
    }

    private function standing(): ?VoucherArchiveStatus
    {
        $archives = app(VoucherArchivesInterface::class);

        return $archives->standing($archives->vouchersOf($this->grant->id))->status;
    }

    private function archive(): TreasuryVoucherArchiveModel
    {
        return TreasuryVoucherArchiveModel::query()->sole();
    }

    /**
     * Somebody does something the first time a file is read
     *
     * @param  Closure(): void  $do
     */
    private function whenFirstRead(Closure $do): void
    {
        $store = $this->store();
        $double = $this->createStub(PrivateFileStoreInterface::class);
        $isFirst = true;
        $double->method('open')->willReturnCallback(static function (string $path) use ($store, $do, &$isFirst): mixed {
            if ($isFirst) {
                $isFirst = false;
                $do();
            }

            return $store->open($path);
        });
        $this->app->instance(PrivateFileStoreInterface::class, $double);
    }
}
