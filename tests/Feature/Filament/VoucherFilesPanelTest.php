<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\PrivateFiles\PrivateFileKind;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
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
