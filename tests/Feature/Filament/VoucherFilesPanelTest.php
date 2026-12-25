<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\PrivateFiles\PrivateFileKind;
use DateTimeImmutable;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\GrantNoticeDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\GrantNotice;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\CreateTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsNotices;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The file of a voucher in the panel: attached, seen, changed for another and taken out
 */
final class VoucherFilesPanelTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsNotices;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        // Only what these tests upload is counted
        FileUploadConfiguration::storage()->deleteDirectory(FileUploadConfiguration::path(withS3Root: false));
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, FiscalYearResource::class, TreasuryAccountResource::class, TreasuryCategoryResource::class]);
        $this->firstYear();
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY, TreasuryPermissions::MANAGE));
    }

    public function test_an_entry_is_written_with_the_file_of_its_voucher(): void
    {
        $this->creating([['file' => $this->uploaded($this->jpegFixture(), 'IMG_1.jpg', 'image/jpeg'), 'document_number' => 'T-1']])
            ->call('create')
            ->assertHasNoFormErrors();

        $voucher = $this->vouchersOf()->vouchers[0];
        $this->assertSame([null, 'T-1', PrivateFileKind::Jpeg], [$voucher->url, $voucher->documentNumber, $voucher->file?->kind]);
        $this->assertCount(1, $this->store()->files);
        $this->assertSame([], $this->temporary(), 'What was uploaded is still on the server');
    }

    public function test_a_voucher_without_a_file_nor_a_link_is_not_one(): void
    {
        $page = $this->creating([['document_number' => 'T-1']]);

        // The browser would say it first, in its own words and only of the link
        $page->assertFormFieldExists('vouchers.'.array_key_first($page->get('data.vouchers')).'.url', static fn (TextInput $field): bool => ! $field->isRequired() && ! $field->isMarkedAsRequired())
            ->call('create')
            ->assertSee('Adjunta el fichero o escribe un enlace.');

        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_what_is_not_a_file_of_the_kinds_taken_is_said_beside_it(): void
    {
        $this->creating([['file' => $this->uploaded($this->fixture('a,b,c'), 'factura.pdf', 'application/pdf')]])
            ->call('create')
            ->assertSee('Este tipo de fichero no se admite');

        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertSame([], $this->store()->files);
    }

    public function test_a_store_that_does_not_answer_keeps_what_was_written_to_try_again(): void
    {
        $this->store()->unavailable = true;
        $page = $this->creating([['file' => $this->uploaded($this->pdfFixture())]])
            ->call('create')
            ->assertSee('No se ha podido guardar el fichero. Inténtalo de nuevo más tarde.');
        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertNotSame([], $this->temporary());

        $this->store()->unavailable = false;
        $page->call('create')->assertHasNoFormErrors();
        $this->assertCount(1, $this->store()->files);
        $this->assertSame([], $this->temporary());
    }

    public function test_an_entry_that_is_refused_leaves_no_file_behind_and_can_be_tried_again(): void
    {
        $page = $this->creating([['file' => $this->uploaded($this->pdfFixture())]])
            ->fillForm(['occurred_on' => '2025-06-01'])
            ->call('create')
            ->assertHasFormErrors(['occurred_on']);
        $this->assertCount(1, $this->store()->released);

        $page->fillForm(['occurred_on' => '2026-06-01'])->call('create')->assertHasNoFormErrors();
        $this->assertCount(1, $this->store()->files);
    }

    public function test_one_the_store_does_not_take_is_said_in_the_dialog_too(): void
    {
        $entry = $this->anEntry(vouchers: [new Voucher(null, 'https://example.com')]);
        $page = $this->changing($entry);
        $path = $this->rowPath($page);
        $this->store()->unavailable = true;

        $page->set($path.'.file', $this->uploaded($this->pdfFixture()))->callMountedAction();
        $this->assertSame('No se ha podido guardar el fichero. Inténtalo de nuevo más tarde.', $page->errors()->first($path.'.file'));
        $this->assertNull($this->vouchersOf($entry)->vouchers[0]->file);

        $this->store()->unavailable = false;
        $page->callMountedAction()->assertHasNoFormErrors();
        $this->assertNotNull($this->vouchersOf($entry)->vouchers[0]->file);
    }

    public function test_too_many_new_files_are_refused_at_once(): void
    {
        $rows = array_map(fn (int $number): array => ['file' => $this->uploaded($this->pdfFixture('F'.$number))], range(1, 6));

        $this->creating($rows)->call('create')->assertSee('Se pueden guardar 5 ficheros nuevos cada vez');

        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertSame([], $this->store()->files);
    }

    public function test_an_entry_shows_its_file_and_its_link(): void
    {
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, file: $this->aFile(str_repeat('a', 245_760))), new Voucher(null, 'https://example.com/b')]);
        $id = $this->vouchersOf($entry)->vouchers[0]->id;

        $page = Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->assertSeeHtml('<a href="'.route('treasury.vouchers.file', ['voucher' => $id]).'" target="_blank" rel="noopener"')
            ->assertSee(['PDF, 240 KB', 'Fuera de la web']);
        $this->assertStringNotContainsString('treasury/vouchers/', $page->html());
    }

    /**
     * The list below the entry, without loading the page again
     */
    public function test_the_page_shows_the_vouchers_as_they_are_once_saved(): void
    {
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, 'F-1', file: $this->aFile()), new Voucher(null, 'https://example.com/b')]);
        $link = fn (): string => route('treasury.vouchers.file', ['voucher' => $this->vouchersOf($entry)->vouchers[0]->id]);
        $first = $link();
        $page = $this->changing($entry)->assertSeeHtml($first);

        // One taken out
        $page->set('mountedActions.0.data.vouchers', array_slice($page->get('mountedActions.0.data.vouchers'), 1, preserve_keys: true));
        $this->saving($page, ['losing_files' => true])
            ->assertDontSeeHtml($first)->assertDontSee('F-1')->assertSee('https://example.com/b');

        // One added
        $page->mountAction(EntryActions::VOUCHERS);
        $this->saving($page, ['vouchers.new' => ['url' => 'https://example.com/c']])
            ->assertSee(['https://example.com/b', 'https://example.com/c']);

        // One with a file now
        $page->mountAction(EntryActions::VOUCHERS)->set($this->rowPath($page).'.file', $this->uploaded($this->jpegFixture(), 'IMG_1.jpg', 'image/jpeg'));
        $this->saving($page, ['vouchers.'.array_key_first($page->get('mountedActions.0.data.vouchers')).'.document_number' => 'F-2'])
            ->assertSeeHtml($link())->assertSee(['JPEG, ', 'F-2']);
    }

    public function test_the_notice_of_a_grant_goes_once_the_file_is_there(): void
    {
        $grant = $this->aGrant();
        $entry = $this->anEntry(vouchers: [new Voucher(null, 'https://example.com')], activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 500)]);
        $page = $this->changing($entry)->assertSee('algún justificante es solo un enlace');

        $page->set($this->rowPath($page).'.file', $this->uploaded($this->pdfFixture()));
        $this->saving($page, ['vouchers.'.array_key_first($page->get('mountedActions.0.data.vouchers')).'.document_number' => 'F-1'])
            ->assertDontSee('algún justificante es solo un enlace');
    }

    public function test_a_file_goes_only_once_it_is_confirmed(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, 'F-1', file: $file)]);
        $page = $this->changing($entry)->assertSchemaComponentHidden('losing_files');
        $path = $this->rowPath($page);

        // Without its file, it needs a link
        $page->set($path.'.remove_file', true)->assertSchemaComponentVisible('losing_files')
            ->callMountedAction();
        $this->assertSame('Adjunta el fichero o escribe un enlace.', $page->errors()->first($path.'.url'));
        $page->set($path.'.url', 'https://example.com')->callMountedAction()->assertHasFormErrors(['losing_files']);
        $this->assertSame([], $this->store()->released);

        $page->fillForm(['losing_files' => true])->callMountedAction()->assertHasNoFormErrors()->assertNotified('Justificantes guardados');
        $this->assertSame([$file->path], $this->store()->released);
        $this->assertNull($this->vouchersOf($entry)->vouchers[0]->file);

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(ChangeHistory::ENTRY)
            ->assertMountedActionModalSee('Fichero del justificante 1: PDF, 1 KB → nada');
    }

    public function test_changing_it_for_another_and_deleting_its_voucher_ask_the_same(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, 'F-1', file: $file)]);

        $page = $this->changing($entry);
        $page->set($this->rowPath($page).'.file', $this->uploaded($this->pdfFixture('otra')))
            ->callMountedAction()->assertHasFormErrors(['losing_files'])
            ->fillForm(['losing_files' => true])->callMountedAction()->assertHasNoFormErrors();
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(ChangeHistory::ENTRY)
            ->assertMountedActionModalSee('Fichero del justificante 1: PDF, 1 KB → otro fichero (PDF, 1 KB)');
        $another = $this->vouchersOf($entry)->vouchers[0]->file;
        $this->assertNotSame($file->path, $another?->path);
        $this->assertSame([$file->path], $this->store()->released);

        $this->changing($entry)->fillForm(['vouchers' => []])
            ->callMountedAction()->assertHasFormErrors(['losing_files'])
            ->fillForm(['losing_files' => true])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame([], $this->vouchersOf($entry)->vouchers);
        $this->assertSame([], $this->store()->files);
    }

    public function test_the_rest_of_a_voucher_changes_without_touching_its_file(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, file: $file)]);

        $page = $this->changing($entry);
        $page->set($this->rowPath($page).'.document_number', 'F-9')->callMountedAction()->assertHasNoFormErrors();

        $voucher = $this->vouchersOf($entry)->vouchers[0];
        $this->assertSame(['F-9', $file->path], [$voucher->documentNumber, $voucher->file?->path]);
        $this->assertSame([], $this->store()->released);
    }

    /**
     * What the page says of the files is never believed: only the entry's own are kept
     */
    public function test_a_file_of_another_entry_cannot_be_taken(): void
    {
        $theirs = $this->anEntry(vouchers: [new Voucher(null, null, file: $this->aFile())]);
        $mine = $this->anEntry(vouchers: [new Voucher(null, 'https://example.com')]);

        $page = $this->changing($mine);
        $page->set($this->rowPath($page).'.id', $this->vouchersOf($theirs)->vouchers[0]->id)
            ->set($this->rowPath($page).'.stored', 'PDF, 1 KB')
            ->set($this->rowPath($page).'.url')
            ->callMountedAction();

        $this->assertSame('https://example.com', $this->vouchersOf($mine)->vouchers[0]->url);
        $this->assertNotNull($this->vouchersOf($theirs)->vouchers[0]->file);
    }

    public function test_files_changed_meanwhile_are_not_written_over_and_nothing_is_stored(): void
    {
        $entry = $this->anEntry();
        $page = $this->changing($entry)->fillForm(['vouchers' => [['file' => $this->uploaded($this->pdfFixture())]]]);
        $service = app(VoucherServiceInterface::class);
        $service->save($entry->id, new VoucherList([new Voucher(null, 'https://example.com')]), (new VoucherList)->fingerprint(), null);

        $page->callMountedAction();

        $this->assertStringContainsString('Alguien ha cambiado los justificantes', implode(' ', $this->notices()));
        $this->assertSame([], $this->store()->files);
        $this->assertSame([], $this->store()->released, 'It was sent to the store for nothing');
        $this->assertSame([], $this->temporary(), 'What was uploaded is still on the server');
    }

    public function test_deleting_the_entry_says_its_files_go_with_it(): void
    {
        $file = $this->aFile();
        $entry = $this->anEntry(vouchers: [new Voucher(null, null, file: $file)]);

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(DeleteAction::class)
            ->assertMountedActionModalSee('con sus justificantes y sus ficheros')
            ->fillForm(['confirmation' => true])
            ->callMountedAction();

        $this->assertSame([$file->path], $this->store()->released);
    }

    #[TestWith([GrantStatus::Granted, true])]
    #[TestWith([GrantStatus::Closed, false])]
    public function test_an_expense_of_a_grant_with_only_a_link_is_told_about(GrantStatus $status, bool $isTold): void
    {
        $grant = $this->aGrant();
        $link = new Voucher(null, 'https://example.com');
        $file = new Voucher(null, null, file: $this->aFile());
        $notice = 'algún justificante es solo un enlace';
        $spent = [$this->share($grant, GrantShareKind::Spent, 500)];
        $told = $this->anEntry(vouchers: [$file, $link], activityId: $grant->activityId, grants: $spent)->id;
        $complete = $this->anEntry(vouchers: [new Voucher(null, 'https://example.com', file: $this->aFile())], activityId: $grant->activityId, grants: $spent)->id;
        $unshared = $this->anEntry(vouchers: [$link], activityId: $grant->activityId)->id;
        $this->editGrant($grant->id, $this->grantData($grant->activityId, $status));

        $page = Livewire::test(ViewTreasuryEntry::class, ['record' => $told]);
        $isTold ? $page->assertSee($notice) : $page->assertDontSee($notice);
        foreach ([$complete, $unshared] as $id) {
            Livewire::test(ViewTreasuryEntry::class, ['record' => $id])->assertDontSee($notice);
        }
    }

    /**
     * As in the account of the grant: what is undone whole is not justified any more
     */
    #[TestWith([1_000, false])]
    #[TestWith([400, true])]
    public function test_an_expense_undone_since_is_only_told_about_while_some_of_it_is_left(int $undone, bool $isTold): void
    {
        $grant = $this->aGrant();
        $entry = $this->anEntry(vouchers: [new Voucher(null, 'https://example.com')], activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);
        $year = app(FiscalYearRepositoryInterface::class)->last();
        $this->assertInstanceOf(FiscalYear::class, $year);
        $this->travelTo('2027-02-15 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved($year);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-02-01'), Money::fromCents($undone), 'Contraasiento', 'De más'));

        $page = Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id]);
        $isTold ? $page->assertSee('algún justificante es solo un enlace') : $page->assertDontSee('algún justificante es solo un enlace');
        $this->assertSame($isTold, array_any(app(GrantAccountInterface::class)->of($grant->id)->notices(new DateTimeImmutable('2027-02-15')), static fn (GrantNoticeDTO $notice): bool => $notice->kind === GrantNotice::OnlyLinks));
    }

    public function test_no_file_is_taken_while_impersonating(): void
    {
        $this->impersonating(ImpersonationMode::Simulate);

        $this->creating([['url' => 'https://example.com']])
            ->assertSee('No se pueden subir ficheros mientras impersonas a otra persona.')
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame([], $this->store()->files);
    }

    /**
     * @param  list<array<string, mixed>>  $vouchers
     * @return Testable<CreateTreasuryEntry>
     */
    private function creating(array $vouchers): Testable
    {
        return Livewire::test(CreateTreasuryEntry::class)->fillForm([
            'occurred_on' => '2026-06-01', 'amount' => '10', 'category_id' => $this->usual('Seguros'), 'concept' => 'Seguro', 'vouchers' => $vouchers,
        ]);
    }

    /**
     * @return Testable<ViewTreasuryEntry>
     */
    private function changing(Entry $entry): Testable
    {
        return Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(EntryActions::VOUCHERS);
    }

    /**
     * As the browser does: what was written last goes in the same request as the button, so the page
     * is asked for its vouchers before they are saved
     *
     * @param  Testable<ViewTreasuryEntry>  $page
     * @param  array<string, mixed>  $written  in the dialog
     * @return Testable<ViewTreasuryEntry>
     */
    private function saving(Testable $page, array $written): Testable
    {
        return $page->update(
            calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
            updates: array_combine(array_map(static fn (string $name): string => 'mountedActions.0.data.'.$name, array_keys($written)), $written),
        )->assertHasNoFormErrors();
    }

    /**
     * Where the page keeps its first voucher
     *
     * @param  Testable<ViewTreasuryEntry>  $page
     */
    private function rowPath(Testable $page): string
    {
        return 'mountedActions.0.data.vouchers.'.array_key_first($page->get('mountedActions.0.data.vouchers'));
    }

    /**
     * As the field keeps it: a list of one
     *
     * @return list<UploadedFile>
     */
    private function uploaded(string $path, string $name = 'factura.pdf', string $type = 'application/pdf'): array
    {
        return [UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path))->mimeType($type)];
    }

    /**
     * What Livewire keeps on its way in
     *
     * @return list<string>
     */
    private function temporary(): array
    {
        return array_values(FileUploadConfiguration::storage()->allFiles(FileUploadConfiguration::path(withS3Root: false)));
    }

    private function vouchersOf(?Entry $entry = null): VoucherList
    {
        return app(VoucherServiceInterface::class)->of($entry->id ?? TreasuryEntryModel::query()->sole()->id);
    }
}
