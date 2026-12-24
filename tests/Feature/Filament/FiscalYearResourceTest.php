<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\EditOpening;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ListFiscalYears;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\OpenFirstFiscalYear;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewFiscalYear;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\FiscalYearActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Asociación → Tesorería → Ejercicios»: the fiscal years and the opening of the first one
 */
final class FiscalYearResourceTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([FiscalYearResource::class, TreasuryAccountResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
    }

    public function test_it_sits_under_the_ledger(): void
    {
        $this->assertSame(PanelNavigationGroup::Association->getLabel(), FiscalYearResource::getNavigationGroup());
        $this->assertSame('Tesorería', FiscalYearResource::getNavigationParentItem());
        $this->assertSame('Ejercicios', FiscalYearResource::getNavigationLabel());
    }

    public function test_without_a_permission_it_stays_out_of_reach(): void
    {
        $year = $this->model($this->firstYear());
        $this->actingAs($this->userWith());

        $this->assertFalse(FiscalYearResource::canViewAny());
        Livewire::test(ListFiscalYears::class)->assertForbidden();
        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])->assertForbidden();
        Livewire::test(EditOpening::class, ['record' => $year->id])->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function onlySee(): array
    {
        return ['seeing' => [TreasuryPermissions::VIEW_ANY], 'closing' => [TreasuryPermissions::CLOSE]];
    }

    #[DataProvider('onlySee')]
    public function test_whoever_does_not_manage_it_only_looks(string $permission): void
    {
        $this->actingAs($this->userWith($permission));
        Livewire::test(OpenFirstFiscalYear::class)->assertForbidden();
        Livewire::test(ListFiscalYears::class)->assertOk()->assertActionHidden('create');

        $year = $this->model($this->firstYear('2025-01-01'));

        Livewire::test(ListFiscalYears::class)
            ->assertCanSeeTableRecords([$year])
            ->assertActionHidden(FiscalYearActions::OPEN_NEXT);
        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])->assertOk()->assertActionHidden('edit')->assertActionHidden('delete');
        Livewire::test(EditOpening::class, ['record' => $year->id])->assertForbidden();
        $this->assertFalse(FiscalYearResource::canDelete($year));
    }

    public function test_the_history_of_the_opening_says_who_changed_what(): void
    {
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        $user->forceFill(['display_name' => 'Marta'])->save();
        $this->actingAs($user);
        Livewire::test(ListFiscalYears::class)->assertActionHidden(ChangeHistory::OPENING);
        $bank = $this->anAccount();
        $year = $this->model($this->firstYear(opening: $this->opening([$bank->id => 10_000])));

        Livewire::test(EditOpening::class, ['record' => $year->id])
            ->fillForm(['balances' => [$bank->id => '1.234,56']])
            ->call('save')
            ->assertHasNoFormErrors();

        // Whoever only looks at the treasury reads it too
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])
            ->mountAction(ChangeHistory::OPENING)
            ->assertMountedActionModalSee(['Apertura corregida', 'Saldo inicial de "Banco": 100,00 € → 1.234,56 €', 'Marta · 15/06/2026']);

        app(FiscalYearServiceInterface::class)->delete($year->id, $user->id);
        Livewire::test(ListFiscalYears::class)
            ->mountAction(ChangeHistory::OPENING)
            ->assertMountedActionModalSee(['Ejercicio eliminado con su apertura', 'Saldo inicial de "Banco": 1.234,56 € → 0,00 €']);
    }

    public function test_the_history_is_not_read_once_the_permission_is_gone(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => 10_000]));
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        $this->actingAs($user);
        $pages = [Livewire::test(ListFiscalYears::class), Livewire::test(ViewFiscalYear::class, ['record' => $year->id])];

        $this->stopManaging($user);

        foreach ($pages as $page) {
            $page->call('mountAction', ChangeHistory::OPENING)->assertForbidden();
        }
    }

    public function test_without_accounts_whoever_opens_the_first_year_is_sent_to_add_them(): void
    {
        Livewire::test(OpenFirstFiscalYear::class)
            ->assertNotified('Crea antes las cuentas de tesorería')
            ->assertRedirect(TreasuryAccountResource::getUrl('create'));
    }

    public function test_the_first_year_opens_with_what_the_form_says(): void
    {
        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);

        Livewire::test(OpenFirstFiscalYear::class)
            ->assertFormSet(['starts_on' => '2026-01-01'])
            ->fillForm([
                'balances' => [$bank->id => '1.500,50', $cash->id => '0'],
                'equity' => [['kind' => 'loan', 'name' => 'Préstamo de la federación', 'amount' => '500']],
                'pendings' => [['direction' => 'receivable', 'concept' => 'Patrocinio', 'amount' => '70,5']],
            ])
            ->assertSee('1.071,00 €')
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified('Primer ejercicio abierto')
            ->assertRedirect(FiscalYearResource::getUrl('view', ['record' => TreasuryFiscalYearModel::query()->sole()]));

        $opening = app(OpeningServiceInterface::class)->current();
        $this->assertSame(150_050, $opening?->balanceOf($bank->id)->cents);
        $this->assertSame(107_100, $opening->socialFund()->cents);
        $this->assertSame(auth()->id(), TreasuryFiscalYearModel::query()->sole()->opened_by);
        // The others follow it: there is no second form
        Livewire::test(OpenFirstFiscalYear::class)
            ->assertNotified('Ya hay un primer ejercicio abierto.')
            ->assertRedirect(FiscalYearResource::getUrl());
    }

    public function test_what_is_not_valid_is_said_beside_its_field(): void
    {
        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);

        Livewire::test(OpenFirstFiscalYear::class)
            ->fillForm(['balances' => [$bank->id => '', $cash->id => '-1']])
            ->call('create')
            ->assertHasFormErrors(['balances.'.$bank->id => 'required', 'balances.'.$cash->id]);

        Livewire::test(OpenFirstFiscalYear::class)
            ->fillForm([
                'starts_on' => '2015-01-01',
                'balances' => [$bank->id => '12,345', $cash->id => '0'],
                'equity' => [['kind' => 'loan', 'name' => "\u{00A0}", 'amount' => '0']],
                'pendings' => [['direction' => null, 'concept' => null, 'amount' => null]],
            ])
            ->call('create')
            ->assertHasFormErrors(['starts_on', 'balances.'.$bank->id, 'equity.0.name', 'equity.0.amount', 'pendings.0.direction', 'pendings.0.concept', 'pendings.0.amount']);

        $this->assertDatabaseCount('treasury_fiscal_years', 0);
    }

    public function test_two_loans_with_the_same_name_are_refused_on_the_list(): void
    {
        $bank = $this->anAccount();

        Livewire::test(OpenFirstFiscalYear::class)
            ->fillForm([
                'balances' => [$bank->id => '0'],
                'equity' => [['kind' => 'loan', 'name' => 'Local', 'amount' => '1'], ['kind' => 'deposit', 'name' => 'LOCAL', 'amount' => '1']],
            ])
            ->call('create')
            ->assertHasErrors(['data.equity']);

        $this->assertDatabaseCount('treasury_fiscal_years', 0);
    }

    public function test_the_opening_is_shown_with_its_social_fund(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening(
            [$bank->id => 150_000],
            [$this->equity(EquityKind::Deposit, 'Fianza del local', 30_000)],
            [$this->pending(PendingDirection::Payable, 'Luz de diciembre', 2_500)],
        ));

        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])
            ->assertOk()
            ->assertSee(['Ejercicio 2026', 'Banco', '1.500,00 €', 'Fianza del local', '300,00 €', 'Luz de diciembre', '25,00 €', '1.775,00 €'])
            ->assertActionVisible('edit');
    }

    public function test_the_opening_is_corrected_while_the_year_is_open(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => -150_050], [$this->equity(EquityKind::Loan, 'Préstamo', 10_000)]));
        $category = TreasuryCategoryModel::query()->where('type', 'equity')->sole()->id;

        $page = Livewire::test(EditOpening::class, ['record' => $year->id])
            ->assertFormSet(['balances' => [$bank->id => '-1500,50']])
            ->assertFormFieldHidden('starts_on');
        $row = array_key_first($page->get('data.equity'));
        $page->set('data.balances.'.$bank->id, '200')
            ->set('data.equity.'.$row.'.name', 'Préstamo de la caja')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Apertura guardada');

        $opening = app(OpeningServiceInterface::class)->current();
        $this->assertSame(20_000, $opening?->balanceOf($bank->id)->cents);
        $this->assertSame([$category, 'Préstamo de la caja'], [$opening->equity[0]->categoryId, $opening->equity[0]->name->value]);

        $this->closed($year);
        Livewire::test(EditOpening::class, ['record' => $year->id])->assertForbidden();
        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])->assertActionHidden('edit')->assertActionHidden('delete');
    }

    public function test_a_year_closed_while_its_opening_was_being_corrected_keeps_it(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => 100]));
        $page = Livewire::test(EditOpening::class, ['record' => $year->id])->fillForm(['balances' => [$bank->id => '5']]);
        $this->closed($year);

        $page->call('save')->assertNotified('El ejercicio ya no está abierto.');

        $this->assertSame(100, app(OpeningServiceInterface::class)->current()?->balanceOf($bank->id)->cents);
    }

    public function test_the_next_year_is_opened_from_the_list(): void
    {
        $this->firstYear('2025-01-01');

        Livewire::test(ListFiscalYears::class)
            ->assertActionHidden('create')
            ->callAction(FiscalYearActions::OPEN_NEXT)
            ->assertNotified('Ejercicio 2026 abierto')
            ->callAction(FiscalYearActions::OPEN_NEXT)
            ->assertNotified('Ejercicio 2027 abierto')
            // It has not started yet
            ->assertActionDisabled(FiscalYearActions::OPEN_NEXT);

        $this->assertSame(['2025', '2026', '2027'], TreasuryFiscalYearModel::query()->orderBy('position')->pluck('label')->all());
        $last = TreasuryFiscalYearModel::query()->where('label', '2027')->sole();
        Livewire::test(ViewFiscalYear::class, ['record' => $last->id])
            ->assertSee('Este ejercicio empieza con lo que deje el anterior, que sigue abierto.')
            ->assertDontSee('Se calcula solo')
            ->assertActionHidden('edit')
            ->assertSeeInOrder(['En caja o en el banco', 'Total de lo que se tiene', 'Fondo social inicial']);
    }

    public function test_deleting_a_year_opened_by_mistake_needs_the_box_ticked(): void
    {
        $first = $this->model($this->firstYear('2025-01-01'));
        $second = $this->model(app(FiscalYearServiceInterface::class)->openNext(null));

        Livewire::test(ListFiscalYears::class)
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($first))
            ->callAction(TestAction::make(DeleteAction::class)->table($second), ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        $this->assertDatabaseCount('treasury_fiscal_years', 2);

        Livewire::test(ListFiscalYears::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($second), ['confirmation' => true])
            ->assertNotified('Ejercicio eliminado');
        $this->assertSame(['2025'], TreasuryFiscalYearModel::query()->pluck('label')->all());

        // From its own page too, which it leaves
        Livewire::test(ViewFiscalYear::class, ['record' => $first->id])
            ->callAction(DeleteAction::class, ['confirmation' => true])
            ->assertRedirect(FiscalYearResource::getUrl());
        $this->assertDatabaseCount('treasury_fiscal_years', 0);
    }

    public function test_a_page_left_open_undoes_nothing_somebody_else_corrected_meanwhile(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => 100]));
        $page = Livewire::test(EditOpening::class, ['record' => $year->id])->fillForm(['balances' => [$bank->id => '5']]);
        $this->correct($this->opening([$bank->id => 200], [$this->equity(EquityKind::Loan, 'Préstamo', 50)]));

        $page->call('save')->assertNotified('Alguien ha cambiado la apertura mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo está.');

        $opening = app(OpeningServiceInterface::class)->current();
        $this->assertSame(200, $opening?->balanceOf($bank->id)->cents);
        $this->assertCount(1, $opening->equity);
    }

    public function test_whoever_fills_the_form_while_the_first_year_is_opened_is_told(): void
    {
        $bank = $this->anAccount();
        $page = Livewire::test(OpenFirstFiscalYear::class)->fillForm(['balances' => [$bank->id => '5']]);
        $this->firstYear(opening: $this->opening([$bank->id => 100]));

        $page->call('create')->assertNotified('Ya hay un primer ejercicio abierto.');

        $this->assertSame(100, app(OpeningServiceInterface::class)->current()?->balanceOf($bank->id)->cents);
    }

    public function test_the_panel_search_leads_to_the_year_and_not_to_its_form(): void
    {
        $year = $this->model($this->firstYear());

        $this->assertTrue(FiscalYearResource::canEdit($year));
        $this->assertSame(FiscalYearResource::getUrl('view', ['record' => $year]), FiscalYearResource::getGlobalSearchResultUrl($year));
        $this->actingAs($this->userWith());
        $this->assertNull(FiscalYearResource::getGlobalSearchResultUrl($year));
    }

    public function test_a_year_no_longer_open_shows_only_the_accounts_it_opened_with(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => 100]));
        $this->anAccount('Añadida después');

        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])->assertSee('Añadida después');
        $this->closed($year);
        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])->assertSee('Banco')->assertDontSee('Añadida después');
    }

    public function test_once_closed_the_first_year_says_what_it_opened_with_as_it_was_called_then(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => 100_000], [$this->equity(EquityKind::Loan, 'Préstamo', 30_000)], [$this->pending(PendingDirection::Payable, 'Imprenta', 5_000)]));
        $this->approved($year);
        $this->editAccount($bank->id, new AccountDataDTO('Otro banco', $bank->type));
        $this->editCategory($this->usual('Préstamo'), new CategoryDataDTO('Aval', CategoryType::Equity, equityKind: EquityKind::Loan));

        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])
            ->assertSee('como se guardó al cerrar el ejercicio')
            ->assertSeeInOrder(['Banco', '1.000,00 €', 'Total de lo que se tiene', 'Préstamo', '300,00 €', 'Imprenta', '50,00 €', 'Fondo social inicial', '650,00 €'])
            ->assertDontSee('Otro banco')
            ->assertDontSee('Aval');

        TreasuryAnnualAccountsModel::query()->sole()->update(['figures' => '{}']);
        Livewire::test(ViewFiscalYear::class, ['record' => $year->id])->assertOk()->assertSee('No se puede leer la copia de las cuentas');
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        Livewire::test(ViewFiscalYear::class, ['record' => $second->id])->assertOk()->assertSee('No se puede leer la copia de las cuentas');
    }

    public function test_what_a_year_starts_with_is_said_to_be_outdated(): void
    {
        $first = $this->firstYear(opening: $this->opening([$this->anAccount()->id => 100_000]));
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        $this->closed($first);
        Livewire::test(ViewFiscalYear::class, ['record' => $second->id])->assertSee('a la espera de la asamblea');

        TreasuryFiscalYearModel::query()->whereKey($first->id)->update(['outdated_since' => now()]);

        Livewire::test(ViewFiscalYear::class, ['record' => $second->id])
            ->assertSee('Hay que reabrirlo y cerrarlo otra vez, y este empezará con las que salgan entonces.')
            ->assertDontSee('a la espera de la asamblea');
    }

    public function test_whoever_stops_managing_with_the_form_open_opens_no_year(): void
    {
        $bank = $this->anAccount();
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $page = Livewire::test(OpenFirstFiscalYear::class)->assertOk()->fillForm(['balances' => [$bank->id => '5']]);

        $this->stopManaging($user);
        $this->assertTrue(FiscalYearResource::canViewAny());

        $page->call('create')->assertForbidden();
        $this->assertDatabaseCount('treasury_fiscal_years', 0);
    }

    public function test_whoever_stops_managing_with_the_opening_on_screen_changes_nothing(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => 100]));
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $page = Livewire::test(EditOpening::class, ['record' => $year->id])->assertOk()->fillForm(['balances' => [$bank->id => '5']]);

        $this->stopManaging($user);
        $this->assertTrue(FiscalYearResource::canViewAny());

        $page->call('save')->assertForbidden();
        $this->assertSame(100, app(OpeningServiceInterface::class)->current()?->balanceOf($bank->id)->cents);
    }

    public function test_a_read_only_impersonation_changes_nothing(): void
    {
        $bank = $this->anAccount();
        $actor = $this->userWith(TreasuryPermissions::MANAGE);
        $actor->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $actor, ImpersonationMode::ReadOnly, 'log-id');
        $refused = __('filament.impersonation_read_only.refused', ['name' => 'Marta']);

        Livewire::test(OpenFirstFiscalYear::class)->fillForm(['balances' => [$bank->id => '5']])->call('create')->assertNotified($refused);
        $this->assertDatabaseCount('treasury_fiscal_years', 0);

        $year = $this->model($this->firstYear(opening: $this->opening([$bank->id => 100])));
        Livewire::test(EditOpening::class, ['record' => $year->id])->fillForm(['balances' => [$bank->id => '5']])->call('save')->assertNotified($refused);
        Livewire::test(ListFiscalYears::class)->callAction(FiscalYearActions::OPEN_NEXT)->assertNotified($refused);
        Livewire::test(ListFiscalYears::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($year), ['confirmation' => true])
            ->assertNotified($refused);

        $this->assertDatabaseCount('treasury_fiscal_years', 1);
        $this->assertSame(100, app(OpeningServiceInterface::class)->current()?->balanceOf($bank->id)->cents);
    }

    private function model(FiscalYear $year): TreasuryFiscalYearModel
    {
        return TreasuryFiscalYearModel::query()->findOrFail($year->id);
    }
}
