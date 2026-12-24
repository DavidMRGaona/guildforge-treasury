<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Wizard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Application\Services\StatementLineServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\DiscardReason;
use Modules\Treasury\Domain\Enums\StatementFormat;
use Modules\Treasury\Domain\Enums\StatementNotice;
use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ListStatementLines;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ManageStatementImports;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\ImportStatementAction;
use Modules\Treasury\Filament\Support\StatementLineActions;
use Modules\Treasury\Filament\Support\StatementTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Modules\Treasury\Tests\Support\ReadsNotices;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Extractos»: importing a file of the bank, its lines and undoing it
 */
final class StatementsPanelTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use ImportsStatements;
    use InteractsWithModulePanel;
    use ReadsNotices;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryAccountResource::class, TreasuryStatementLineResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->bank = $this->anAccount('Banco', iban: self::IBAN);
        $this->year = $this->firstYear('2026-01-01', $this->opening([$this->bank->id => 10_000]));
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();

        parent::tearDown();
    }

    public function test_every_choice_has_its_text(): void
    {
        $texts = [
            ...array_map(StatementTexts::refusal(...), StatementRefusal::cases()),
            ...array_map(static fn (StatementProblem $problem): ?string => StatementTexts::failure(StatementUnreadableException::because($problem)), StatementProblem::cases()),
            ...array_map(static fn (StatementNotice $notice): string => StatementTexts::text('notices.'.$notice->value), StatementNotice::cases()),
            ...array_map(static fn (StatementFormat $format): string => StatementTexts::text('formats.'.$format->value), StatementFormat::cases()),
            ...array_map(static fn (DiscardReason $reason): string => StatementTexts::text('reasons.'.$reason->value), DiscardReason::cases()),
            TreasuryAccountResource::refusal(AccountRefusal::HasStatements),
        ];

        foreach ($texts as $text) {
            $this->assertStringNotContainsString('treasury::', (string) $text);
        }
    }

    public function test_only_whoever_writes_the_ledger_sees_them(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA DE ANA']])));

        foreach ([[TreasuryPermissions::VIEW_ANY], [TreasuryPermissions::CLOSE]] as $permissions) {
            $this->actingAs($this->userWith(...$permissions));
            $this->get(TreasuryStatementLineResource::getUrl())->assertForbidden();
            $this->get(TreasuryStatementLineResource::getUrl('imports'))->assertForbidden();
        }

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->get(TreasuryStatementLineResource::getUrl())->assertOk()->assertSee('CUOTA DE ANA');
        $this->get(TreasuryStatementLineResource::getUrl('imports'))->assertOk()->assertSee('01/03/2026');
    }

    public function test_a_norma_43_file_is_imported_and_the_upload_forgotten(): void
    {
        $page = $this->wizard($this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA DE ANA'], ['260304', -1_250, 'LUZ']])))
            ->tap($this->next(0))
            ->assertHasNoFormErrors()
            ->assertMountedActionModalSee('El fichero es de la cuenta "Banco".')
            ->assertMountedActionModalDontSee('Fila con los títulos')
            ->tap($this->next(1))
            ->assertMountedActionModalSee(['2 líneas nuevas', 'Del 01/03/2026 al 31/03/2026', 'Saldo final según el banco: 117,50 €']);
        $this->assertNotSame([], $this->uploads());

        $page->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(['2 líneas importadas'], $this->notices());
        $this->assertSame(['2026-03-02 3000 CUOTA DE ANA', '2026-03-04 -1250 LUZ'], $this->linesOf($this->bank->id));
        $this->assertSame([], $this->uploads());
    }

    public function test_giving_up_forgets_the_upload_too(): void
    {
        $page = $this->wizard($this->norma43($this->norma43Account([['260302', 1]])))->tap($this->next(0));
        $this->assertNotSame([], $this->uploads());

        $page->unmountAction();

        $this->assertSame([], $this->uploads());
        $this->assertSame([], $this->linesOf($this->bank->id));
    }

    public function test_the_columns_of_a_sheet_are_proposed_and_then_remembered(): void
    {
        $this->wizard($this->csv([['02/03/2026', 'Cuota', '30,00', '130,00']]))
            ->tap($this->next(0))
            ->assertMountedActionModalSee(['Elige qué hay en cada columna', 'Fila 2: Fecha · Concepto · Importe · Saldo'])
            ->assertSchemaStateSet(['header_row' => '2', 'day' => 'Fecha', 'text' => ['Concepto'], 'amount' => 'Importe', 'balance' => 'Saldo', 'charge' => null])
            ->tap($this->next(1))
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $this->assertSame(['2026-03-02 3000 Cuota'], $this->linesOf($this->bank->id));

        $this->wizard($this->csv([['04/04/2026', 'Luz', '-5,00', '125,00']]))->tap($this->next(0))->assertMountedActionModalSee('Se usan las columnas que se eligieron');
    }

    public function test_choosing_another_row_proposes_its_columns(): void
    {
        $page = $this->wizard("Fecha;Total\r\nMovimientos;del mes\r\nDía;Qué;Cargo;Abono\r\n02/03/2026;Luz;5,00;\r\n")
            ->tap($this->next(0))
            ->assertSchemaStateSet(['header_row' => null, 'day' => null])
            ->fillForm(['header_row' => '3'])
            ->assertSchemaStateSet(['day' => null, 'charge' => null])
            ->fillForm(['day' => 'Día', 'text' => ['Qué'], 'charge' => 'Cargo'])
            ->tap($this->next(1))
            ->assertHasFormErrors(['day']);

        $page->fillForm(['credit' => 'Abono'])->tap($this->next(1))->assertHasNoFormErrors()->callMountedAction();

        $this->assertSame(['2026-03-02 -500 Luz'], $this->linesOf($this->bank->id));
    }

    public function test_a_file_that_is_none_is_refused_at_once(): void
    {
        $this->wizard("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".'an old .xls', 'extracto.xls')->tap($this->next(0))->assertHasFormErrors(['file']);
    }

    public function test_what_is_wrong_is_told_without_what_the_file_says(): void
    {
        $page = $this->wizard($this->csv([['02/03/2026', 'Cuota de Ana', 'treinta', '130,00']]))
            ->tap($this->next(0))
            ->tap($this->next(1))
            ->assertMountedActionModalSee('La fila 3 no tiene un importe que se pueda leer en la columna "Importe con su signo"')
            ->assertMountedActionModalDontSee('treinta');

        $page->callMountedAction();

        $this->assertStringContainsString('La fila 3', $this->notices()[0]);
        $this->assertSame([], $this->linesOf($this->bank->id));
        $this->assertSame([], $this->uploads());
    }

    public function test_a_file_of_an_unknown_account_needs_saying_which(): void
    {
        $other = $this->anAccount('Sin IBAN');
        $page = $this->wizard($this->norma43($this->norma43Account([['260303', 200]], but: ['account' => '999900010000007777'])), accountId: $other->id)
            ->tap($this->next(0))
            ->assertMountedActionModalSee(['Acabada en 7777', 'He comprobado que el fichero es de esta cuenta'])
            ->tap($this->next(1))
            ->assertHasFormErrors(['is_this_account']);

        $page->fillForm(['is_this_account' => true])->tap($this->next(1))->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(['2026-03-03 200 MOVIMIENTO'], $this->linesOf($other->id));
    }

    public function test_one_passed_over_may_be_said_to_be_another(): void
    {
        $contents = $this->csv([['02/03/2026', 'Cuota', '30,00']], ['Fecha', 'Concepto', 'Importe']);
        $this->importFile($this->bank->id, $contents, StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto'], 'amount' => ['Importe']]));

        $this->wizard($contents)
            ->tap($this->next(0))
            ->tap($this->next(1))
            ->assertMountedActionModalSee(['Ninguna línea nueva', '02/03/2026 · Cuota · +30,00 €'])
            ->fillForm(['others' => ['3']])
            ->assertMountedActionModalSee('1 línea nueva')
            ->callMountedAction();

        $this->assertCount(2, $this->linesOf($this->bank->id));
    }

    public function test_only_accounts_of_a_bank_are_offered(): void
    {
        $this->anAccount('Caja', AccountType::Cash);
        $this->anAccount('Vieja', isActive: false);

        Livewire::test(ListStatementLines::class)
            ->mountAction(ImportStatementAction::NAME)
            ->assertSchemaStateSet(['account_id' => $this->bank->id])
            ->assertMountedActionModalDontSee(['Caja', 'Vieja']);
    }

    public function test_nothing_is_imported_once_the_permission_is_gone(): void
    {
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $page = $this->wizard($this->norma43($this->norma43Account([['260302', 1]])))->tap($this->next(0))->tap($this->next(1));

        $this->stopManaging($user);
        $page->callMountedAction();

        $this->assertSame([], $this->linesOf($this->bank->id));
    }

    public function test_somebody_only_looking_as_another_imports_nothing(): void
    {
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $user, ImpersonationMode::ReadOnly, 'log-id');

        $this->wizard($this->norma43($this->norma43Account([['260302', 1]])))->callMountedAction();

        $this->assertSame([], $this->linesOf($this->bank->id));
    }

    public function test_the_tray_shows_what_waits_and_what_was_discarded_apart(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA'], ['260303', -100, 'LUZ']])));
        [$fee, $light] = $this->lines();

        $page = Livewire::test(ListStatementLines::class)
            ->assertCanSeeTableRecords([$fee, $light])
            ->mountAction($this->on(StatementLineActions::DISCARD, $light))
            ->fillForm(['reason' => DiscardReason::Other->value])
            ->callMountedAction()
            ->assertHasFormErrors(['note'])
            ->fillForm(['note' => 'Se devolvió'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertCanSeeTableRecords([$fee])
            ->assertCanNotSeeTableRecords([$light])
            ->set('activeTab', 'discarded')
            ->assertCanSeeTableRecords([$light])
            ->assertSee('Descartada: Otro. Se devolvió');

        $page->callAction($this->on(StatementLineActions::RECOVER, $light));

        $this->assertFalse($light->refresh()->isDiscarded());
        $this->assertSame(['1 línea descartada', '1 línea recuperada'], $this->notices());
    }

    public function test_many_are_discarded_at_once(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000], ['260303', -100], ['260304', -1]])));

        Livewire::test(ListStatementLines::class)
            ->selectTableRecords(array_slice($this->lines(), 0, 2))
            ->callAction(TestAction::make(StatementLineActions::DISCARD_MANY)->table()->bulk(), ['reason' => DiscardReason::Repeated->value]);

        $this->assertSame(['2 líneas descartadas'], $this->notices());
        $this->assertSame(1, TreasuryStatementLineModel::query()->pending()->count());
    }

    public function test_one_dealt_with_meanwhile_is_told_and_its_dialog_does_not_vanish(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));
        [$line] = $this->lines();
        $page = Livewire::test(ListStatementLines::class)->mountAction($this->on(StatementLineActions::DISCARD, $line));
        app(StatementLineServiceInterface::class)->discard([$line->id], DiscardReason::Cancelled, null, null);

        $page->fillForm(['reason' => DiscardReason::Repeated->value])->callMountedAction();

        $this->assertSame(['Ya estaban resueltas y no ha cambiado nada'], $this->notices());
        $this->assertSame('cancelled', $line->refresh()->discard_reason);
    }

    public function test_a_line_says_what_has_to_be_known_of_it(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'TRANSF. ANA']])));
        $this->importFile($this->bank->id, $this->csv([['02/03/2026', 'Transferencia', '30,00', '130,00']]), $this->columns());

        Livewire::test(ListStatementLines::class)
            ->assertSee('Puede estar repetida: hay otra del mismo día e importe, "TRANSF. ANA"', escape: true)
            ->filterTable('notice', 'doubtful')
            ->assertCountTableRecords(1);

        $this->closed($this->year);
        Livewire::test(ListStatementLines::class)->assertSee('Su ejercicio está cerrado');
    }

    public function test_a_line_without_text_says_the_same_of_itself(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA']])));
        $this->importFile($this->bank->id, $this->csv([['02/03/2026', '', '30,00', '130,00']]), $this->columns());
        $line = TreasuryStatementLineModel::query()->whereNull('text')->sole();

        Livewire::test(ListStatementLines::class)
            ->filterTable('notice', 'doubtful')
            ->assertCanSeeTableRecords([$line])
            ->assertCountTableRecords(1)
            ->assertSee('Sin texto')
            ->assertSeeHtml('<span class="sm:hidden">02/03/2026</span>')
            ->assertSee('Puede estar repetida');
    }

    public function test_a_sheet_of_an_unknown_account_asks_the_same(): void
    {
        $page = $this->wizard($this->csv([['02/03/2026', 'Cuota', '30,00', '130,00']], above: 'Cuenta;'.self::OTHER_IBAN), 'extracto.csv')
            ->tap($this->next(0))
            ->assertMountedActionModalSee(['Acabada en 6789', 'He comprobado que el fichero es de esta cuenta'])
            ->tap($this->next(1))
            ->assertHasFormErrors(['is_this_account']);

        $page->fillForm(['is_this_account' => true])->tap($this->next(1))->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame(['2026-03-02 3000 Cuota'], $this->linesOf($this->bank->id));
    }

    public function test_the_rows_not_read_are_told_with_their_numbers(): void
    {
        $this->wizard($this->csv([['02/03/2026', 'Cuota', '30,00', '130,00'], ['', 'Total', '30,00', ''], ['', 'Fin', '', '']]), 'extracto.csv')
            ->tap($this->next(0))->tap($this->next(1))
            ->assertMountedActionModalSee('No se han leído 2 filas de debajo de la tabla (de la 4 a la 5).');
    }

    public function test_undoing_says_which_ones_wait_again(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA']])));
        $import = TreasuryStatementImportModel::query()->sole();
        $this->importFile($this->bank->id, $this->csv([['02/03/2026', 'Cuota nueva', '30,00', '130,00']]), $this->columns());
        app(StatementLineServiceInterface::class)->discard([TreasuryStatementLineModel::query()->whereNotNull('repeats_line_id')->sole()->id], DiscardReason::Repeated, null, null);

        Livewire::test(ManageStatementImports::class)
            ->mountAction($this->on('delete', $import))
            ->assertMountedActionModalSee('1 línea de otro extracto, descartada por estar repetida en este, volverá a quedar por resolver.');
    }

    public function test_an_import_is_undone_whole_after_reading_what_goes(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000], ['260303', 1]])));
        $import = TreasuryStatementImportModel::query()->sole();

        Livewire::test(ManageStatementImports::class)
            ->assertCanSeeTableRecords([$import])
            ->mountAction($this->on(DeleteAction::getDefaultName() ?? 'delete', $import))
            ->assertMountedActionModalSee(['¿Deshacer la importación?', 'Se borran sus 2 líneas.'])
            ->callMountedAction()
            ->assertHasFormErrors(['confirmation'])
            ->fillForm(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame([], $this->linesOf($this->bank->id));
        $this->assertSame(['Importación deshecha'], $this->notices());
    }

    public function test_an_import_changed_meanwhile_is_not_undone(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));
        $page = Livewire::test(ManageStatementImports::class)->mountAction($this->on('delete', TreasuryStatementImportModel::query()->sole()));
        app(StatementLineServiceInterface::class)->discard([$this->lines()[0]->id], DiscardReason::Repeated, null, null);

        $page->fillForm(['confirmation' => true])->callMountedAction();

        $this->assertStringContainsString('Alguien ha cambiado algo', $this->notices()[0]);
        $this->assertCount(1, $this->linesOf($this->bank->id));
    }

    public function test_an_import_undone_meanwhile_is_told(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));
        $import = TreasuryStatementImportModel::query()->sole();
        $page = Livewire::test(ManageStatementImports::class)->mountAction($this->on('delete', $import));
        $imports = app(StatementImportServiceInterface::class);
        $imports->undo($import->id, $imports->undoing($import->id)->fingerprint, null);

        $page->call('$refresh')->assertActionNotMounted();

        $this->assertSame(['El extracto importado ya no está.'], $this->notices());
    }

    public function test_the_history_says_which_account_and_nothing_of_the_lines(): void
    {
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['260302', 3_000, 'CUOTA DE ANA']])));

        Livewire::test(ManageStatementImports::class)
            ->mountAction(ChangeHistory::STATEMENTS)
            ->assertMountedActionModalSee(['Extracto importado', 'Cuenta: nada → Banco', 'Formato: nada → Norma 43', 'Saldo final: nada → 130,00 €'])
            ->assertMountedActionModalDontSee('ANA');
    }

    /**
     * @return Testable<ListStatementLines>
     */
    private function wizard(string $contents, string $name = 'extracto.txt', ?string $accountId = null): Testable
    {
        return Livewire::test(ListStatementLines::class)
            ->mountAction(ImportStatementAction::NAME)
            ->fillForm(['account_id' => $accountId ?? $this->bank->id, 'file' => UploadedFile::fake()->createWithContent($name, $contents)]);
    }

    /**
     * Goes on from a step: the browser says which one it is on, and Filament's helper always says the first
     *
     * @return Closure(Testable<ListStatementLines>): void
     */
    private function next(int $step): Closure
    {
        return static function (Testable $page) use ($step): void {
            $list = $page->instance();
            self::assertInstanceOf(ListStatementLines::class, $list);
            $wizard = $list->getSchema((string) $list->getMountedActionSchemaName())?->getComponent(static fn (mixed $component): bool => $component instanceof Wizard);
            $page->call('callSchemaComponentMethod', $wizard instanceof Component ? $wizard->getKey() : null, 'nextStep', [$step]);
        };
    }

    private function on(string $action, TreasuryStatementLineModel|TreasuryStatementImportModel $record): TestAction
    {
        return TestAction::make($action)->table($record);
    }

    /**
     * @return list<TreasuryStatementLineModel>
     */
    private function lines(): array
    {
        return array_values(TreasuryStatementLineModel::query()->orderBy('position')->get()->all());
    }

    /**
     * @return list<string>
     */
    private function uploads(): array
    {
        return array_values(Storage::disk(FileUploadConfiguration::disk())->allFiles(FileUploadConfiguration::directory()));
    }
}
