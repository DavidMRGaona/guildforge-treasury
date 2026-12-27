<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ListFiscalYears;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ViewTreasuryBudget;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The page of the accounts of a year, open and closed
 */
final class ViewClosingTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use ImportsStatements;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private const string MONEY_LEFT = 'Subvenciones cerradas en las que sobra dinero';

    private Account $bank;

    private FiscalYear $year;

    private UserModel $treasurer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([FiscalYearResource::class, TreasuryAccountResource::class, TreasuryBudgetResource::class, TreasuryEntryResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class, TreasuryStatementLineResource::class, TreasuryActivityResource::class]);
        $this->travelTo('2027-02-01 10:00:00');
        $this->treasurer = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE);
        $this->actingAs($this->treasurer);
        $this->bank = $this->anAccount();
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000]));
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();

        parent::tearDown();
    }

    public function test_an_open_year_shows_what_its_accounts_would_be(): void
    {
        $this->anEntry(EntryKind::Income, 30_000);
        $this->aPending($this->year, activityId: $this->anActivity('Jornadas')->id);

        $this->page()
            ->assertSee('Cierre del ejercicio 2026')
            // Ledger, adjustments and year
            ->assertSeeInOrder(['Resultado', 'Donaciones', '300,00 €', 'Suministros', 'Libro: 0,00 € · Ajustes: +90,00 €', 'Excedente del ejercicio', '210,00 €'])
            ->assertSeeInOrder(['En caja o en el banco', 'Total de lo que se tiene', '1.300,00 €', 'Luz de diciembre', 'Pendiente de pago, de 2026', 'Total de lo que se debe', '90,00 €', 'Fondo social inicial', '1.000,00 €', 'Patrimonio neto', '1.210,00 €'])
            ->assertSee('Jornadas')
            ->assertSee('Ninguna subvención tiene cobros ni gastos')
            ->assertSee('Todavía no se ha escrito.');
    }

    public function test_it_says_what_to_look_at_before_closing(): void
    {
        $grant = $this->aGrant();
        $grants = $this->usual('Subvenciones de la actividad');
        $this->anEntry(EntryKind::Income, 600_000, categoryId: $grants, grants: [$this->share($grant, GrantShareKind::Received, 100_000)]);
        $this->anEntry(cents: 2_000, activityId: $grant->activityId);
        $this->anEntry(EntryKind::Equity, 5_000, categoryId: $this->anEquityCategory('Entradas de otros', EquityKind::ThirdParty)->id, movement: EquityMovement::ThirdPartyCollected);
        $this->aDraft(BudgetOwner::fiscalYear($this->year->id));
        $this->anEntry(cents: 1_000, accountId: $this->anAccount('Caja', AccountType::Cash)->id);

        $this->page()
            ->assertSee('La caja "Caja" se queda en -10,00 € el 01/03/2026.')
            ->assertDontSee('01/03/2026..')
            ->assertSee('Hay saldos sin comprobar el 31/12/2026')
            ->assertSee('no coinciden con el libro: Banco, Caja.')
            ->assertSee('Un cobro de subvenciones sin imputar')
            ->assertSee('Un gasto de una actividad subvencionada sin imputar del todo')
            ->assertSee('Si falta algo por imputar, saldrá menos. Si el resto lo paga la asociación, está bien así.')
            ->assertSee('Ayuntamiento · 2026/14 (1.000,00 €)')
            ->assertSee('Entradas de otros (50,00 €)')
            ->assertSee('Hay un borrador del presupuesto sin aprobar')
            ->assertSee('La memoria está sin escribir')
            ->assertSee('Ley 19/2013')
            ->assertDontSee('No hay presupuesto aprobado')
            ->assertDontSee('pendientes de ejercicios anteriores');

        $this->aCheck($this->bank, 703_000, '2026-12-31');
        $this->page()->assertDontSee('libro: Banco')->assertSee('no coinciden con el libro: Caja.')->assertSee('Comprobado y sin diferencia');
    }

    public function test_what_is_settled_already_has_nothing_to_be_shared(): void
    {
        $grants = $this->usual('Subvenciones de la actividad');
        $grant = $this->aGrant();
        // Of before the first year: in one of its own a grant is told as it is spent
        $this->correct($this->opening([$this->bank->id => 100_000], [], [$this->pending(PendingDirection::Receivable, 'Subvención de 2025', 60_000)]));
        $owed = TreasuryPendingModel::query()->sole();
        $bill = $this->aPending($this->year, cents: 40_000, concept: 'Carpas', categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, grantId: $grant->id);
        $this->approved($this->year);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $income = $this->anEntry(EntryKind::Income, 60_000, '2027-01-10', categoryId: $grants, activityId: $grant->activityId, settles: $owed->id);
        $this->anEntry(EntryKind::Expense, 40_000, '2027-01-11', categoryId: $this->usual('Material y juegos'), activityId: $grant->activityId, settles: $bill->id);

        $this->page($second)->assertDontSee('sin imputar');
        $this->assertSame(0, TreasuryEntryResource::grantUnshared(TreasuryEntryModel::query())->count());
        $account = app(GrantAccountInterface::class)->of($grant->id);
        $this->assertSame([0, ['Subvenciones de la actividad' => 60_000]], [$account->unshared->cents, array_map(static fn (Money $amount): int => $amount->cents, $account->otherIncome)]);

        // What neither of them settles is still to be shared
        $this->anEntry(EntryKind::Income, 500, '2027-01-12', categoryId: $grants);
        $this->anEntry(EntryKind::Expense, 500, '2027-01-12', activityId: $grant->activityId);
        $this->page($second)->assertSee('Un cobro de subvenciones sin imputar')->assertSee('Un gasto de una actividad subvencionada sin imputar del todo');
        $this->assertNotSame($income->id, TreasuryEntryResource::grantUnshared(TreasuryEntryModel::query())->sole()->id);
    }

    public function test_it_says_what_the_bank_says_until_its_last_day_and_nobody_dealt_with(): void
    {
        $this->page()->assertDontSee('del banco sin resolver');
        $savings = $this->anAccount('Ahorro');
        $this->importFile($this->bank->id, $this->norma43($this->norma43Account([['261230', -1_000, 'UNO'], ['261231', -500, 'DOS'], ['270102', -300, 'TRES']], from: '261201', to: '270131')), fileAccount: 0);
        $this->importFile($savings->id, $this->norma43($this->norma43Account([['261215', 200, 'INTERESES']], from: '261201', to: '261231', but: ['account' => '210008131023456789'])), fileAccount: 0);

        $this->page()->assertSee('3 líneas del banco sin resolver')->assertSee('Hasta el 31/12/2026: Banco (2), Ahorro (1).');

        $interest = TreasuryStatementLineModel::query()->where('account_id', $savings->id)->sole();
        app(StatementMatchServiceInterface::class)->enter($interest->id, new StatementEntryDTO(EntryKind::Income, 'Intereses', $this->usual('Otros ingresos')), null);
        $this->page()->assertSee('Hasta el 31/12/2026: Banco (2).');

        // It is told, and stops nobody
        $this->page()->callAction('closeYear')->assertHasNoFormErrors()->assertDontSee('del banco sin resolver');
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'status' => 'closed']);
    }

    public function test_what_goes_below_zero_after_the_year_is_not_told_of_it(): void
    {
        $cash = $this->anAccount('Caja', AccountType::Cash);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->anEntry(cents: 1_000, on: '2027-01-10', accountId: $cash->id);

        $this->page()->assertDontSee('Hay algo por debajo de cero');
    }

    public function test_money_paid_for_others_is_not_told_as_theirs(): void
    {
        $this->anEntry(EntryKind::Equity, 5_000, categoryId: $this->anEquityCategory('Pedido conjunto', EquityKind::ThirdParty)->id, movement: EquityMovement::ThirdPartyHandedOver);

        $this->page()
            ->assertSee('Hay dinero adelantado por cuenta de terceros')
            ->assertSee('Pedido conjunto (50,00 €)')
            ->assertSee('Adelantado por cuenta de terceros')
            ->assertDontSee('Hay dinero de terceros');
    }

    public function test_a_copy_that_cannot_be_read_is_told_and_the_year_reopened(): void
    {
        $this->closed($this->year);
        TreasuryAnnualAccountsModel::query()->sole()->update(['figures' => '{}']);

        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->assertOk()->assertSee('No se puede leer la copia de las cuentas');
        $this->page()
            ->assertOk()
            ->assertSee('No se puede leer la copia de las cuentas')
            ->assertSee('Reabre el ejercicio y ciérralo otra vez.')
            ->assertDontSee('Patrimonio neto')
            ->assertActionHidden('writeReport')
            ->callAction('reopenYear', ['confirmation' => true])
            ->assertHasNoFormErrors()
            ->assertDontSee('No se puede leer la copia de las cuentas')
            ->assertSee('Patrimonio neto');
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'status' => 'open']);
    }

    public function test_a_year_over_one_that_cannot_be_read_says_so(): void
    {
        $this->approved($this->year);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        TreasuryAnnualAccountsModel::query()->sole()->update(['figures' => null]);

        $this->page()->assertSee('no sería lo que aprobó la asamblea');
        $this->page($second)->assertOk()->assertSee('Este ejercicio parte de las cuentas de uno anterior')->assertActionHidden('closeYear')->assertDontSee('Antes de cerrar');
    }

    public function test_what_an_earlier_year_left_is_told_while_it_is_not_settled(): void
    {
        $this->aPending($this->year, PendingDirection::Receivable, 12_000, 'Rifa');
        $this->approved($this->year);
        $second = app(FiscalYearServiceInterface::class)->openNext(null);

        $this->page($second)
            ->assertSee('El ejercicio no ha terminado')
            ->assertActionDisabled('closeYear')
            ->assertSee('Rifa (120,00 €)');
    }

    public function test_it_is_closed_from_its_page_and_reopened_with_a_box(): void
    {
        $this->anEntry(cents: 3_000);
        $page = $this->page()
            ->mountAction('closeYear')
            ->assertMountedActionModalSee(['Se guarda una copia', 'Patrimonio neto', '970,00 €'])
            ->callMountedAction()
            ->assertNotified('Ejercicio cerrado')
            ->assertSee('Cuentas del ejercicio 2026')
            ->assertDontSee('Antes de cerrar')
            ->assertActionHidden('closeYear');

        $this->assertSame($this->treasurer->id, TreasuryAnnualAccountsModel::query()->sole()->closed_by);

        $page->callAction('reopenYear')->assertHasActionErrors(['confirmation']);
        $this->assertSame('closed', TreasuryFiscalYearModel::query()->sole()->status);
        $page->unmountAction()->callAction('reopenYear', ['confirmation' => true])->assertHasNoActionErrors()->assertNotified('Ejercicio reabierto')->assertSee('Antes de cerrar');
        $this->assertNull(TreasuryAnnualAccountsModel::query()->sole()->figures);
    }

    public function test_what_changes_while_the_dialog_is_open_is_not_closed_unseen(): void
    {
        $page = $this->page()->mountAction('closeYear');
        $this->anEntry(cents: 3_000);

        $page->callMountedAction()->assertNotified('Algo ha cambiado desde que abriste la página, y no se ha guardado nada. Revisa las cifras y vuelve a intentarlo.');
        $this->assertSame('open', TreasuryFiscalYearModel::query()->sole()->status);
    }

    public function test_what_the_assembly_approved_is_written_down_with_a_box(): void
    {
        $this->closeYear($this->year->id);
        $page = $this->page();

        $page->mountAction('approveYear')
            ->assertMountedActionModalSee('Patrimonio neto')
            ->fillForm(['assembly_on' => '2026-12-31', 'minutes' => " \u{00A0} "])
            ->callMountedAction()
            ->assertHasActionErrors(['assembly_on', 'minutes', 'confirmation']);
        $this->assertSame('closed', TreasuryFiscalYearModel::query()->sole()->status);

        $page->fillForm(['assembly_on' => '2027-01-20', 'minutes' => 'Acta 1/2027', 'confirmation' => true])
            ->assertMountedActionModalSee(['Asamblea del 20 de enero de 2027, Acta 1/2027', 'Se cerró el 01/02/2027'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Cuentas aprobadas')
            ->assertSee('Asamblea del 20/01/2027 (Acta 1/2027)')
            ->assertActionHidden('approveYear')
            ->assertActionHidden('reopenYear');
        $this->assertDatabaseHas('treasury_fiscal_years', ['id' => $this->year->id, 'status' => 'approved']);
        $this->assertDatabaseHas('treasury_annual_accounts', ['fiscal_year_id' => $this->year->id, 'approved_by' => $this->treasurer->id]);
    }

    public function test_what_changes_in_a_grant_after_closing_is_told_and_stops_nothing(): void
    {
        $grant = $this->aGrant();
        $this->anEntry(cents: 2_000, grants: [$this->share($grant, GrantShareKind::Spent, 2_000)]);
        $this->closed($this->year);
        $this->page()->assertDontSee('Antes de aprobar');

        // Justified, it counts the same
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified));
        $this->page()->assertDontSee('Antes de aprobar');
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified, ['granted' => Money::fromCents(1_000)]));

        $this->page()->assertSee('Antes de aprobar')->assertSee('Alguna subvención ha cambiado')->assertActionEnabled('approveYear')->assertSee('Queda por cobrar 20,00 €');
    }

    public function test_what_was_left_of_a_closed_grant_is_told_as_the_income_it_is(): void
    {
        $grant = $this->aGrant();
        $this->anEntry(EntryKind::Income, 100_000, categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, 100_000)]);
        $this->anEntry(cents: 60_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 60_000)]);
        $this->page()->assertSee('Queda sin gastar 400,00 €')->assertDontSee(self::MONEY_LEFT);

        $this->closeGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));
        $this->page()
            ->assertSee(self::MONEY_LEFT)
            ->assertSee('Lo que no se ha gastado ni devuelto de ellas ya no es una deuda y cuenta como ingreso: Ayuntamiento · 2026/14.')
            ->assertDontSee('Subvenciones cobradas y sin gastar')
            ->assertDontSee('Queda sin gastar');

        // It counted in its year: the following one has nothing to say of it
        $this->approved($this->year);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        Livewire::test(ViewClosing::class, ['record' => $next->id])->assertOk()->assertDontSee(self::MONEY_LEFT);
    }

    /** What it paid for was given up the year after: that year has the money, though the grant tells no income */
    public function test_what_is_left_of_a_closed_grant_later_is_told_in_the_year_that_has_it(): void
    {
        $grant = $this->aGrant();
        $this->anEntry(EntryKind::Income, 100_000, categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, 100_000)]);
        $this->anEntry(cents: 60_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 60_000)]);
        $pending = $this->aPending($this->year, cents: 40_000, activityId: $grant->activityId, grantId: $grant->id);
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));
        $this->page()->assertDontSee(self::MONEY_LEFT);

        $this->approved($this->year);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->writeOff($pending->id, $next, 'Otros ingresos');
        Livewire::test(ViewClosing::class, ['record' => $next->id])->assertOk()->assertSee(self::MONEY_LEFT)->assertSee('Ayuntamiento · 2026/14');

        // And only there
        $this->approved($next);
        $after = app(FiscalYearServiceInterface::class)->openNext(null);
        Livewire::test(ViewClosing::class, ['record' => $after->id])->assertOk()->assertDontSee(self::MONEY_LEFT);
    }

    /** All of it had counted already, so the year after gets nothing, though there is more than what was granted */
    public function test_a_closed_grant_cut_once_its_year_is_approved_is_not_told_in_the_next_one(): void
    {
        $grant = $this->aGrant();
        $this->movesOf($grant, 100_000, 100_000);
        $this->closeGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));

        $this->assertNothingIsLeftNextYear($grant, $this->grantData($grant->activityId, GrantStatus::Closed, ['granted' => Money::fromCents(60_000)]));
    }

    public function test_what_is_said_of_before_once_its_year_is_approved_is_not_told_in_the_next_one(): void
    {
        $activity = $this->anActivity()->id;
        $data = fn (GrantStatus $status, int $spent): GrantDataDTO => $this->grantData($activity, $status, [
            'granted' => Money::fromCents(150_000), 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents($spent)),
        ]);
        $grant = app(GrantServiceInterface::class)->create($data(GrantStatus::Granted, 100_000), null);
        $this->movesOf($grant, 50_000, 50_000);
        $this->closeGrant($grant->id, $data(GrantStatus::Closed, 100_000));

        $this->assertNothingIsLeftNextYear($grant, $data(GrantStatus::Closed, 60_000));
    }

    /** 900 € came in and 1.000 € were spent: what the accounts have over is still to be collected */
    public function test_a_closed_grant_with_something_still_to_be_collected_has_no_money_left(): void
    {
        app(FiscalYearServiceInterface::class)->delete($this->year->id, null);
        $this->year = $this->firstYear(opening: $this->opening([$this->bank->id => 100_000], [], [$this->pending(PendingDirection::Receivable, 'Subvención', 100_000)]));
        $pendingId = TreasuryPendingModel::query()->sole()->id;
        $activity = $this->anActivity()->id;
        $data = fn (GrantStatus $status): GrantDataDTO => $this->grantData($activity, $status, ['grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(null, null, [$pendingId])]);
        $grant = app(GrantServiceInterface::class)->create($data(GrantStatus::Granted), null);
        $this->anEntry(EntryKind::Income, 60_000, categoryId: $this->usual('Subvenciones de la actividad'), settles: $pendingId);
        $this->movesOf($grant, 30_000, 100_000);
        $this->closeGrant($grant->id, $data(GrantStatus::Closed));
        $this->page()->assertDontSee(self::MONEY_LEFT);

        // 200 € more come in, so 100 € of what came in are left
        $this->editGrant($grant->id, $data(GrantStatus::Granted));
        $this->movesOf($grant, 20_000, 0);
        $this->closeGrant($grant->id, $data(GrantStatus::Closed));
        $this->page()->assertSee(self::MONEY_LEFT);
    }

    /**
     * Its year approved, what is said of it is changed: it changes no figure of the next one
     */
    private function assertNothingIsLeftNextYear(Grant $grant, GrantDataDTO $data): void
    {
        $this->page()->assertDontSee(self::MONEY_LEFT);
        $this->approved($this->year);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->closeGrant($grant->id, $data);

        $this->assertSame(0, app(ClosingServiceInterface::class)->show($next->id)->accounts->balance->surplus->cents);
        Livewire::test(ViewClosing::class, ['record' => $next->id])->assertOk()->assertDontSee(self::MONEY_LEFT);
    }

    private function movesOf(Grant $grant, int $received, int $spent): void
    {
        $this->anEntry(EntryKind::Income, $received, categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, $received)]);

        if ($spent > 0) {
            $this->anEntry(cents: $spent, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, $spent)]);
        }
    }

    public function test_an_outdated_year_is_not_approved(): void
    {
        $this->closed($this->year);
        TreasuryFiscalYearModel::query()->sole()->update(['outdated_since' => now()]);

        $this->page()->assertActionDisabled('approveYear')->assertSee('Para aprobarlo hay que reabrirlo');
    }

    public function test_whoever_is_approving_is_told_that_a_payment_changed_the_year_meanwhile(): void
    {
        $this->closed($this->year);
        $page = $this->page()->mountAction('approveYear')->fillForm(['assembly_on' => '2027-01-20', 'minutes' => 'Acta 1/2027', 'confirmation' => true]);
        TreasuryFiscalYearModel::query()->sole()->update(['outdated_since' => now()]);

        $page->callMountedAction()->assertNotified('El ejercicio está desfasado: ha cambiado algún cobro automático después de cerrarlo. Reábrelo y ciérralo otra vez.');
        $this->assertSame('closed', TreasuryFiscalYearModel::query()->sole()->status);
    }

    public function test_the_report_is_written_until_it_is_approved(): void
    {
        $page = $this->page()
            ->callAction('writeReport', ['text' => "Un buen año.\nCon torneo.", 'inventory' => '', 'reference' => 'Inventario'])
            ->assertHasActionErrors(['reference']);
        $page->unmountAction()
            ->callAction('writeReport', ['text' => "Un buen año.\nCon torneo.", 'inventory' => '1.250,50', 'reference' => 'Inventario a 31/12/2026'])
            ->assertHasNoActionErrors()
            ->assertSee('Un buen año.')
            ->assertSee('1.250,50 €')
            ->assertSee('Inventario a 31/12/2026');

        $this->closed($this->year);
        $this->page()->callAction('writeReport', ['text' => 'Otro'])->assertHasNoActionErrors();
        $this->approveYear($this->year->id);
        $this->page()->assertActionHidden('writeReport')->assertActionHidden('reopenYear')->assertSee('Acta 2/2027');
    }

    public function test_each_permission_does_its_part(): void
    {
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->page()->assertActionHidden('closeYear')->assertActionVisible('writeReport');

        $this->actingAs($this->userWith(TreasuryPermissions::CLOSE));
        $this->page()->assertActionVisible('closeYear')->assertActionHidden('writeReport');

        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $this->page()->assertActionHidden('closeYear')->assertActionHidden('writeReport');

        $this->actingAs($this->userWith());
        $this->get(FiscalYearResource::getUrl('closing', ['record' => $this->year->id]))->assertForbidden();
    }

    public function test_the_list_leads_to_it(): void
    {
        $year = TreasuryFiscalYearModel::query()->sole();

        Livewire::test(ListFiscalYears::class)->assertTableActionHasLabel('closing', 'Preparar el cierre', $year);
        $this->closed($this->year);
        Livewire::test(ListFiscalYears::class)->assertTableActionHasLabel('closing', 'Ver las cuentas', $year->fresh());
    }

    /**
     * @return Testable<ViewClosing>
     */
    private function page(?FiscalYear $year = null): Testable
    {
        return Livewire::test(ViewClosing::class, ['record' => ($year ?? $this->year)->id])->assertOk();
    }
}
