<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\BudgetRefusal;
use Modules\Treasury\Domain\Enums\BudgetSource;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\EditActivityBudgetDraft;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ListTreasuryActivities;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ViewTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\EditTreasuryBudgetDraft;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ListTreasuryBudgets;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ViewTreasuryBudget;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\BudgetActions;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsNotices;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Asociación → Tesorería → Presupuestos», and the budget in the page of an activity
 */
final class TreasuryBudgetResourceTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsNotices;

    private const string CHANGED = 'Alguien ha cambiado el borrador o el nombre de alguna partida mientras lo tenías abierto, y no se ha guardado nada. Recarga la página para ver cómo está.';

    private const string UNAVAILABLE = 'Alguna partida ya no existe o no está activa, y no se ha guardado nada. Deja en blanco las desactivadas y vuelve a guardar.';

    private const array APPROVAL = ['assembly_on' => '2026-03-14', 'minutes' => 'Acta 1/2026', 'confirmation' => true];

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    private BudgetOwner $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryBudgetResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));
        $this->year = $this->firstYear();
        $this->owner = BudgetOwner::fiscalYear($this->year->id);
    }

    public function test_it_sits_under_the_treasury(): void
    {
        $this->assertSame('Tesorería', TreasuryBudgetResource::getNavigationParentItem());
        $this->assertSame('Presupuestos', TreasuryBudgetResource::getNavigationLabel());
    }

    public function test_every_refusal_source_and_change_has_its_text(): void
    {
        $texts = [
            'activities.refusals.has_budget', 'years.refusals.has_budget', 'categories.refusals.in_budget', 'categories.fixed.in_budget',
            ...array_map(static fn (BudgetRefusal $refusal): string => 'budgets.refusals.'.$refusal->value, BudgetRefusal::cases()),
            ...array_map(static fn (BudgetSource $source): string => 'budgets.sources.'.$source->value, BudgetSource::cases()),
            ...array_map(static fn (string $action): string => 'history.actions.budget.'.$action, ['created', 'updated', 'approved', 'fixed', 'deleted']),
            ...array_map(static fn (string $field): string => 'history.fields.'.$field, ['budget_version', 'budget_amount', 'assembly_on', 'minutes']),
        ];

        foreach (['es', 'en'] as $locale) {
            foreach ($texts as $text) {
                $this->assertTrue(app('translator')->hasForLocale('treasury::messages.'.$text, $locale), $locale.' '.$text);
            }
        }
    }

    public function test_without_a_permission_it_stays_out_of_reach(): void
    {
        $this->aDraft($this->owner);
        $this->actingAs($this->userWith());

        Livewire::test(ListTreasuryBudgets::class)->assertForbidden();
        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->assertForbidden();
        Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])->assertForbidden();
    }

    public function test_each_does_what_their_permission_lets_them(): void
    {
        $this->aDraft($this->owner);
        $page = fn () => Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->assertOk();

        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $page()->assertActionHidden(BudgetActions::EDIT)->assertActionHidden(BudgetActions::APPROVE)->assertActionHidden(BudgetActions::DELETE);
        Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])->assertForbidden();

        // Whoever prepares it does not approve it
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $page()->assertActionVisible(BudgetActions::EDIT)->assertActionHidden(BudgetActions::APPROVE)->assertActionVisible(BudgetActions::DELETE);

        $this->actingAs($this->userWith(TreasuryPermissions::CLOSE));
        $page()->assertActionHidden(BudgetActions::EDIT)->assertActionHidden(BudgetActions::DELETE)
            ->callAction(BudgetActions::APPROVE, self::APPROVAL)
            ->assertNotified('Presupuesto aprobado');
        $this->assertDatabaseHas('treasury_budgets', ['status' => 'approved', 'minutes' => 'Acta 1/2026']);
    }

    public function test_a_draft_is_prepared_and_written(): void
    {
        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])
            ->assertSee('Sin presupuesto aprobado')
            ->callAction(BudgetActions::START, ['source' => 'blank'])
            ->assertRedirect(TreasuryBudgetResource::getUrl('draft', ['record' => $this->year->id]));

        $rent = $this->usual('Alquiler del local');
        $gifts = $this->usual('Donaciones');
        Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])
            ->fillForm(['amounts' => [$rent => '-1']])
            ->call('save')
            ->assertHasFormErrors(['amounts.'.$rent => 'El importe no puede ser negativo.'])
            ->fillForm(['amounts' => [$rent => 'mucho']])
            ->call('save')
            ->assertHasFormErrors(['amounts.'.$rent])
            ->fillForm(['amounts' => [$rent => '1.200,50', $gifts => '0']])
            ->assertSee('-1.200,50 €')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(TreasuryBudgetResource::getUrl('view', ['record' => $this->year->id]));
        $this->assertDatabaseCount('treasury_budget_lines', 2);
        $this->assertDatabaseHas('treasury_budget_lines', ['category_id' => $rent, 'amount_cents' => 120_050, 'category_name' => null]);
        $this->assertDatabaseHas('treasury_budget_lines', ['category_id' => $gifts, 'amount_cents' => 0]);

        // Blank again: it is out of the budget
        Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])->fillForm(['amounts' => [$gifts => '']])->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseCount('treasury_budget_lines', 1);
        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->assertSee(['Borrador de la versión 1', '1.200,50 €']);
    }

    public function test_approving_asks_for_the_assembly_and_the_box(): void
    {
        $this->aDraft($this->owner);

        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])
            ->mountAction(BudgetActions::APPROVE)
            ->assertMountedActionModalSee(['Alquiler del local', '300,00 €'])
            ->setActionData(['assembly_on' => '2026-06-16', 'minutes' => ' ', 'confirmation' => false])
            ->callMountedAction()
            ->assertHasFormErrors(['assembly_on', 'minutes', 'confirmation']);
        $this->assertDatabaseHas('treasury_budgets', ['status' => 'draft']);

        $page = Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])
            ->callAction(BudgetActions::APPROVE, self::APPROVAL)
            ->assertSee('Versión 1, aprobada en la asamblea del 14/03/2026 (Acta 1/2026)')
            ->assertActionHidden(BudgetActions::APPROVE)
            ->assertActionHidden(BudgetActions::EDIT)
            ->assertActionVisible(BudgetActions::START);
        $page->mountAction(BudgetActions::VERSIONS)->assertMountedActionModalSee(['Versión 1, aprobada', 'Alquiler del local']);
        Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])->assertNotFound();
        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->mountAction(ChangeHistory::BUDGET)
            ->assertMountedActionModalSee(['Presupuesto aprobado', 'Asamblea: nada → 14/03/2026', '"Alquiler del local": nada → 300,00 €']);
    }

    public function test_an_empty_draft_is_told_instead_of_approved(): void
    {
        app(BudgetServiceInterface::class)->startDraft($this->owner, BudgetSource::Blank, null);

        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->mountAction(BudgetActions::APPROVE)
            ->assertNotified('El borrador está vacío: escribe antes lo previsto en alguna partida.');
    }

    public function test_what_somebody_did_with_the_page_open_is_told_and_nothing_is_undone(): void
    {
        $this->aDraft($this->owner);
        $rent = $this->usual('Alquiler del local');
        $view = fn () => Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id]);
        $edit = Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id]);
        $approve = $view()->mountAction(BudgetActions::APPROVE)->setActionData(self::APPROVAL);
        $delete = $view()->mountAction(BudgetActions::DELETE)->assertMountedActionModalSee(['Alquiler del local', '300,00 €'])->setActionData(['confirmation' => true]);
        $this->saveDraft($this->owner, ['Donaciones' => 1]);

        $edit->fillForm(['amounts' => [$rent => '5']])->call('save')->assertNotified(self::CHANGED);
        $approve->callMountedAction()->assertNotified(self::CHANGED);
        $delete->callMountedAction()->assertNotified(self::CHANGED);
        $this->assertDatabaseHas('treasury_budgets', ['status' => 'draft']);

        $gone = 'Ya no hay ningún borrador: alguien lo ha borrado, aprobado o fijado. No se ha guardado nada.';
        $edit = Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id]);
        $approve = $view()->mountAction(BudgetActions::APPROVE)->setActionData(self::APPROVAL);
        $delete = $view()->mountAction(BudgetActions::DELETE)->setActionData(['confirmation' => true]);
        $this->deleteDraft($this->owner);
        $edit->fillForm(['amounts' => [$rent => '5']])->call('save')->assertNotified($gone);
        $approve->callMountedAction()->assertNotified($gone);
        $delete->callMountedAction()->assertNotified($gone);

        $start = $view()->mountAction(BudgetActions::START)->setActionData(['source' => 'blank']);
        $this->aDraft($this->owner);
        $start->callMountedAction()->assertNotified('Ya hay un borrador. Cámbialo o bórralo antes de preparar otro.');

        $edit = Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id]);
        $this->closed($this->year);
        $edit->fillForm(['amounts' => [$rent => '5']])->call('save')->assertNotified('El ejercicio está cerrado y a la espera de la asamblea: su presupuesto no cambia. Para cambiarlo hay que reabrirlo.');
        $view()->assertActionHidden(BudgetActions::EDIT)->assertActionHidden(BudgetActions::APPROVE)->assertSee('Se quedó sin decidir')
            ->callAction(BudgetActions::DELETE, ['confirmation' => true])->assertNotified('Borrador borrado');
        $this->assertDatabaseCount('treasury_budgets', 0);
    }

    public function test_a_category_switched_off_with_something_written_is_never_dropped_in_silence(): void
    {
        $category = $this->aCategory('Antigua');
        $this->aDraft($this->owner);
        $page = Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])->fillForm(['amounts' => [$category->id => '5']]);
        $this->editCategory($category->id, new CategoryDataDTO('Antigua', CategoryType::Expense, ModelLine::OtherCosts, isActive: false));

        $page->call('save')->assertNotified(self::UNAVAILABLE);
        $this->assertDatabaseCount('treasury_budget_lines', 2);
    }

    public function test_an_amount_written_for_a_category_deleted_since_is_never_lost_in_silence(): void
    {
        $category = $this->aCategory('Antigua');
        $this->aDraft($this->owner);
        $page = Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])->fillForm(['amounts' => [$category->id => '5', $this->usual('Donaciones') => '7']]);
        app(CategoryServiceInterface::class)->delete($category->id);

        $page->call('save')->assertNotified(self::UNAVAILABLE);
        $this->assertDatabaseMissing('treasury_budget_lines', ['amount_cents' => 700]);

        // Told once: its field is not there to be left blank
        $page->call('save')->assertHasNoFormErrors()->assertRedirect(TreasuryBudgetResource::getUrl('view', ['record' => $this->year->id]));
        $this->assertDatabaseHas('treasury_budget_lines', ['amount_cents' => 700]);
    }

    public function test_the_dialog_repeats_the_assembly_before_it_is_approved(): void
    {
        $this->aDraft($this->owner);

        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])
            ->mountAction(BudgetActions::APPROVE)
            ->assertMountedActionModalDontSee('Quedará así para siempre')
            ->setActionData(['assembly_on' => '2026-03-14', 'minutes' => 'Acta 1/2026'])
            ->assertMountedActionModalSee(['Quedará así para siempre', 'Asamblea del 14 de marzo de 2026, Acta 1/2026']);
    }

    public function test_an_assembly_earlier_than_that_of_the_version_in_force_is_told_and_approved(): void
    {
        $warning = 'La fecha es anterior a la de la versión vigente';
        $this->aDraft($this->owner, ['Donaciones' => 1]);
        $this->approveBudget($this->year, '2026-06-14');
        $this->aDraft($this->owner, ['Donaciones' => 70_000]);

        $page = Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])
            ->mountAction(BudgetActions::APPROVE)
            ->setActionData(['assembly_on' => '2026-06-14'])
            ->assertMountedActionModalDontSee($warning)
            ->setActionData(['assembly_on' => '2026-06-13'])
            ->assertMountedActionModalSee([$warning, 'La vigente es la versión 1, de la asamblea del 14 de junio de 2026.'])
            ->setActionData([...self::APPROVAL, 'confirmation' => false])
            ->callMountedAction()
            ->assertHasFormErrors(['confirmation'])
            ->setActionData(self::APPROVAL)
            ->callMountedAction()
            ->assertNotified('Presupuesto aprobado');

        // The list, the page and the versions follow the number, never the day
        $page->assertSee('Versión 2, aprobada en la asamblea del 14/03/2026')
            ->mountAction(BudgetActions::VERSIONS)
            ->assertMountedActionModalSee(['Versión 2, aprobada', 'Versión 1, aprobada']);
        Livewire::test(ListTreasuryBudgets::class)
            ->assertTableColumnStateSet('version', 2, $this->year->id)
            ->assertTableColumnStateSet('assembly_on', '14/03/2026', $this->year->id)
            ->assertTableColumnStateSet('planned', '+700,00 €', $this->year->id);
        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->mountAction(ChangeHistory::BUDGET)
            ->assertMountedActionModalSee(['Asamblea: nada → 14/06/2026', 'Asamblea: nada → 14/03/2026']);
    }

    public function test_the_pages_ask_the_database_the_same_with_more_categories_and_versions(): void
    {
        $page = fn () => Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->assertOk();
        $queries = static function (callable $show): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $show();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $shows = [
            'page' => $page,
            'versions' => static fn () => $page()->mountAction(BudgetActions::VERSIONS)->assertMountedActionModalSee('Versión 1'),
            'approve' => static fn () => $page()->mountAction(BudgetActions::APPROVE)->assertMountedActionModalSee('Donaciones'),
        ];
        $actor = $this->userWith(TreasuryPermissions::MANAGE)->id;
        $this->aDraft($this->owner, ['Donaciones' => 1]);
        $this->approveBudget($this->year, actorId: $actor);
        $this->aDraft($this->owner, ['Donaciones' => 2]);
        array_map($queries, $shows);
        $short = array_map($queries, $shows);

        $many = ['Donaciones' => 1, 'Ventas' => 2, 'Seguros' => 3, 'Suministros' => 4, 'Alquiler del local' => 5];
        $this->saveDraft($this->owner, $many);
        $this->approveBudget($this->year, actorId: $this->userWith(TreasuryPermissions::MANAGE)->id);
        $this->aDraft($this->owner, $many);

        $this->assertSame($short, array_map($queries, $shows));
    }

    public function test_only_whoever_manages_the_treasury_fixes_the_budget_of_an_activity(): void
    {
        $activity = $this->anActivity();
        $this->aDraft(BudgetOwner::activity($activity->id));
        $page = fn () => Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertOk();
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE);
        $this->actingAs($user);
        $open = $page()->mountAction(BudgetActions::FIX);

        foreach ([TreasuryPermissions::VIEW_ANY, TreasuryPermissions::CLOSE] as $permission) {
            $this->actingAs($this->userWith($permission));
            $page()->assertActionHidden(BudgetActions::FIX)->assertActionHidden(BudgetActions::START)->assertActionHidden(BudgetActions::DELETE);
        }

        // With the dialog open already
        $this->actingAs($user);
        $this->stopManaging($user);
        $open->call('callMountedAction');
        $this->assertDatabaseHas('treasury_budgets', ['activity_id' => $activity->id, 'status' => 'draft']);
    }

    public function test_copying_the_year_before_says_what_it_leaves_out(): void
    {
        $category = $this->aCategory('Antigua');
        $this->aDraft($this->owner, ['Donaciones' => 100, 'Antigua' => 200]);
        $this->approveBudget($this->year);
        $this->editCategory($category->id, new CategoryDataDTO('Antigua', CategoryType::Expense, ModelLine::OtherCosts, isActive: false));
        $next = app(FiscalYearServiceInterface::class)->openNext(null);

        Livewire::test(ViewTreasuryBudget::class, ['record' => $next->id])->callAction(BudgetActions::START, ['source' => 'previous_year']);
        $this->assertContains('No se han copiado estas partidas, porque ya no están activas: Antigua', $this->notices());
        $this->assertDatabaseHas('treasury_budgets', ['fiscal_year_id' => $next->id, 'version' => 1, 'status' => 'draft']);
    }

    public function test_it_tells_what_was_expected_against_what_there_has_been(): void
    {
        $this->aDraft($this->owner);
        $this->approveBudget($this->year);
        $this->editCategory($this->usual('Donaciones'), new CategoryDataDTO('Regalos', CategoryType::Income, ModelLine::GrantsAndDonations));
        $this->anEntry(EntryKind::Income, 12_300, categoryId: $this->usual('Regalos'));
        $this->anEntry(cents: 33_000);
        $this->anEntry(cents: 1_500, categoryId: $this->usual('Seguros'));

        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])
            ->assertSeeInOrder(['Donaciones', 'Hoy se llama "Regalos"', '500,00 €', '123,00 €', '-377,00 €', '24 %', 'Alquiler del local', '+30,00 €', '110 %', 'Seguros', 'Sin presupuestar', '+15,00 €']);
        Livewire::test(ListTreasuryBudgets::class)->assertSee(['2026', 'Aprobado', '14/03/2026', '+200,00 €']);
    }

    public function test_the_budget_of_an_activity_is_fixed_by_whoever_manages_it(): void
    {
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $activity = $this->anActivity();
        $draftUrl = TreasuryActivityResource::getUrl('budget-draft', ['record' => $activity->id]);
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertSee('Sin presupuesto fijado')
            ->callAction(BudgetActions::START, ['source' => 'blank'])->assertRedirect($draftUrl);
        Livewire::test(EditActivityBudgetDraft::class, ['record' => $activity->id])
            ->fillForm(['amounts' => [$this->usual('Alquiler del local') => '100']])->call('save')->assertHasNoFormErrors();
        $this->anEntry(cents: 8_000, activityId: $activity->id);
        Livewire::test(ListTreasuryActivities::class)->assertSee('Borrador en preparación');

        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])
            ->callAction(BudgetActions::FIX)
            ->assertNotified('Presupuesto fijado')
            ->assertSee(['Versión 1, fijada', '100,00 €', '-20,00 €', 'Ejecutado: 80 %', 'Por ejercicio']);
        Livewire::test(ListTreasuryActivities::class)->assertSee('Fijado');
        $this->assertDatabaseHas('treasury_budgets', ['activity_id' => $activity->id, 'status' => 'fixed']);

        app(ActivityServiceInterface::class)->archive($activity->id, null);
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertActionHidden(BudgetActions::START)->assertActionVisible(BudgetActions::VERSIONS);
    }

    public function test_whoever_loses_the_permission_with_a_page_open_changes_nothing(): void
    {
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $this->aDraft($this->owner);
        $edit = Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])->fillForm(['amounts' => [$this->usual('Donaciones') => '1']]);
        $delete = Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])->mountAction(BudgetActions::DELETE)->setActionData(['confirmation' => true]);
        $next = app(FiscalYearServiceInterface::class)->openNext(null);
        $start = Livewire::test(ViewTreasuryBudget::class, ['record' => $next->id])->mountAction(BudgetActions::START)->setActionData(['source' => 'blank']);
        $this->stopManaging($user);

        $edit->call('save')->assertForbidden();
        $delete->call('callMountedAction');
        $start->call('callMountedAction');
        $this->assertDatabaseHas('treasury_budget_lines', ['amount_cents' => 50_000]);
        $this->assertDatabaseMissing('treasury_budgets', ['fiscal_year_id' => $next->id]);
    }

    public function test_a_read_only_impersonation_reads_everything_and_changes_nothing(): void
    {
        $this->aDraft($this->owner);
        $this->approveBudget($this->year);
        $this->aDraft($this->owner, source: BudgetSource::Current);
        $actor = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE);
        $actor->forceFill(['display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $actor, ImpersonationMode::ReadOnly, 'log-id');
        $refused = __('filament.impersonation_read_only.refused', ['name' => 'Marta']);
        $page = fn () => Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id]);

        Livewire::test(EditTreasuryBudgetDraft::class, ['record' => $this->year->id])->fillForm(['amounts' => [$this->usual('Donaciones') => '1']])->call('save')->assertNotified($refused);
        $page()->callAction(BudgetActions::APPROVE, self::APPROVAL)->assertNotified($refused);
        $page()->callAction(BudgetActions::DELETE, ['confirmation' => true])->assertNotified($refused);
        $page()->mountAction(BudgetActions::VERSIONS)->assertMountedActionModalSee('Versión 1, aprobada');
        $page()->mountAction(ChangeHistory::BUDGET)->assertMountedActionModalSee('Presupuesto aprobado');
        $this->assertSame(['draft', 'approved'], TreasuryBudgetModel::query()->orderByDesc('version')->pluck('status')->all());
    }

    public function test_a_longer_list_asks_the_database_no_more(): void
    {
        $queries = static function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListTreasuryBudgets::class)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->aDraft($this->owner);
        $this->approveBudget($this->year);
        $queries();
        $short = $queries();
        $this->aDraft(BudgetOwner::fiscalYear(app(FiscalYearServiceInterface::class)->openNext(null)->id), source: BudgetSource::PreviousYear);

        $this->assertSame($short, $queries());
    }
}
