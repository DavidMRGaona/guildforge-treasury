<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Filament\Support\PanelNavigationGroup;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ListTreasuryActivities;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ViewTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\CreateTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\EditTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ListTreasuryGrants;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ViewTreasuryGrant;
use Modules\Treasury\Filament\Support\ActivityActions;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\GrantActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Asociación → Tesorería → Subvenciones»
 */
final class TreasuryGrantResourceTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    private const string GONE = 'La subvención ya no existe: alguien la ha borrado.';

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryGrantResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->firstYear();
    }

    /** Another module has its own "Subvenciones": with one address for both, only one of them opens */
    public function test_its_address_says_it_is_of_the_treasury(): void
    {
        $this->assertSame('subvenciones-de-tesoreria', TreasuryGrantResource::getSlug());
        $this->assertStringEndsWith('/admin/subvenciones-de-tesoreria', TreasuryGrantResource::getUrl());
    }

    public function test_it_sits_under_the_treasury(): void
    {
        $this->assertSame(PanelNavigationGroup::Association->getLabel(), TreasuryGrantResource::getNavigationGroup());
        $this->assertSame(['Tesorería', 'Subvenciones'], [TreasuryGrantResource::getNavigationParentItem(), TreasuryGrantResource::getNavigationLabel()]);
    }

    public function test_every_choice_refusal_and_change_has_its_text(): void
    {
        $texts = [
            ...array_map(static fn (GrantRefusal $refusal): string => 'grants.refusals.'.$refusal->value, GrantRefusal::cases()),
            ...array_map(static fn (GrantStatus $status): string => 'grants.statuses.'.$status->value, GrantStatus::cases()),
            ...array_map(static fn (GrantStatus $status): string => 'grants.helpers.statuses.'.$status->value, GrantStatus::cases()),
            ...array_map(static fn (GrantShareKind $kind): string => 'grants.shares.kinds.'.$kind->value, GrantShareKind::cases()),
            ...array_map(static fn (GrantShareKind $kind): string => 'grants.fields.'.$kind->value, GrantShareKind::cases()),
            ...array_map(static fn (GrantShareKind $kind): string => 'history.fields.grant_'.$kind->value, GrantShareKind::cases()),
            ...array_map(static fn (EntryRefusal $refusal): string => 'entries.refusals.'.$refusal->value, EntryRefusal::cases()),
            ...array_map(static fn (ActivityRefusal $refusal): string => 'activities.refusals.'.$refusal->value, ActivityRefusal::cases()),
            ...array_map(static fn (string $action): string => 'history.actions.grant.'.$action, ['created', 'updated', 'deleted']),
            ...array_map(static fn (string $field): string => 'history.fields.'.$field, [
                'granter', 'reference', 'purpose', 'activity', 'grant_status', 'requested_amount', 'granted_amount', 'granted_on', 'runs_from', 'runs_until', 'justify_by', 'report', 'notes',
            ]),
        ];

        foreach (['es', 'en'] as $locale) {
            foreach ($texts as $text) {
                $this->assertTrue(app('translator')->hasForLocale('treasury::messages.'.$text, $locale), $locale.' '.$text);
            }
        }
    }

    public function test_without_a_permission_it_stays_out_of_reach(): void
    {
        $grant = $this->aGrant();
        $this->actingAs($this->userWith());

        Livewire::test(ListTreasuryGrants::class)->assertForbidden();
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertForbidden();
        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])->assertForbidden();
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
        $grant = $this->model($this->aGrant());
        $this->actingAs($this->userWith($permission));

        Livewire::test(ListTreasuryGrants::class)->assertCanSeeTableRecords([$grant])
            ->assertActionHidden(TestAction::make('edit')->table($grant))
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($grant));
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertOk()->assertSee('Ayuntamiento')->assertActionHidden(GrantActions::SPEND);
        Livewire::test(CreateTreasuryGrant::class)->assertForbidden();
        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])->assertForbidden();
    }

    public function test_one_is_asked_for_and_granted(): void
    {
        $activity = $this->anActivity();
        Livewire::test(CreateTreasuryGrant::class)
            ->fillForm(['granter' => ' Ayuntamiento ', 'reference' => '2026/14', 'activity_id' => $activity->id, 'purpose' => 'Premios', 'requested' => '1.500'])
            ->call('create')
            ->assertHasNoFormErrors();

        $grant = TreasuryGrantModel::query()->sole();
        $this->assertSame(['Ayuntamiento', 'requested', 150_000, null], [$grant->granter, $grant->status, $grant->requested_cents, $grant->granted_cents]);

        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])
            ->fillForm(['status' => 'granted'])
            ->call('save')
            ->assertHasFormErrors(['granted', 'granted_on'])
            ->fillForm(['granted' => '1000', 'granted_on' => '2026-02-01', 'runs_from' => '2026-05-02', 'runs_until' => '2026-05-01'])
            ->call('save')
            ->assertHasFormErrors(['runs_until' => 'No puede terminar antes de empezar.'])
            ->fillForm(['runs_until' => '2026-12-31', 'justify_by' => '2027-01-31', 'report' => "Primera línea\nSegunda"])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(TreasuryGrantResource::getUrl('view', ['record' => $grant->id]));

        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])
            ->assertSee(['Ayuntamiento · 2026/14', 'Concedida', '1.000,00 €', '31/01/2027', 'Segunda', 'Anuncia quién financia la actividad'])
            ->mountAction(ChangeHistory::GRANT)
            ->assertMountedActionModalSee(['Subvención añadida', 'Estado: Solicitada → Concedida', 'Concedido: nada → 1.000,00 €', 'Fin del plazo de justificación: nada → 31/01/2027']);
    }

    public function test_what_is_not_valid_is_said_beside_its_field(): void
    {
        $activity = $this->anActivity();
        $page = Livewire::test(CreateTreasuryGrant::class)
            ->fillForm(['granter' => "\u{00A0}", 'reference' => '', 'activity_id' => $activity->id, 'requested' => '0'])
            ->call('create')
            ->assertHasFormErrors(['granter', 'reference', 'requested'])
            ->fillForm(['granter' => 'Ayuntamiento', 'reference' => '2026/14', 'requested' => null]);

        app(ActivityServiceInterface::class)->archive($activity->id, null);
        $page->call('create')->assertHasFormErrors(['activity_id']);
        $this->assertDatabaseCount('treasury_grants', 0);
    }

    public function test_it_is_not_refused_with_money_shared_to_it(): void
    {
        $grant = $this->aGrant();
        $this->anEntry(grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);

        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])
            ->fillForm(['status' => 'rejected'])
            ->call('save')
            ->assertHasFormErrors(['status'])
            ->assertSee(GrantActions::refusal(GrantRefusal::HasShares));
        $this->assertDatabaseHas('treasury_grants', ['id' => $grant->id, 'status' => 'granted']);
    }

    public function test_the_list_and_the_page_say_how_it_goes(): void
    {
        $grant = $this->model($this->aGrant());
        $over = $this->model($this->aGrant($grant->activity_id, GrantStatus::Closed, '2025/7'));
        $this->receive($grant, 60_000);
        $this->anEntry(cents: 50_000, concept: 'Imprenta', grants: [$this->share($this->entity($grant), GrantShareKind::Spent, 45_050)]);

        Livewire::test(ListTreasuryGrants::class)
            ->assertCanSeeTableRecords([$grant, $over], inOrder: true)
            ->assertSee(['600,00 €', '149,50 €', '1.000,00 €'])
            ->filterTable('status', ['closed'])
            ->assertCanNotSeeTableRecords([$grant])
            ->filterTable('status', [])
            ->searchTable('2025/7')
            ->assertCanSeeTableRecords([$over])
            ->assertCanNotSeeTableRecords([$grant]);

        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])
            ->assertSee(['400,00 €', '450,50 €', '149,50 €', 'Imprenta', 'De una entrada de 500,00 €'])
            ->assertDontSee('Todavía no tiene cobros');
        Livewire::test(ViewTreasuryGrant::class, ['record' => $over->id])->assertSee('Todavía no tiene cobros')->assertDontSee('Anuncia quién');
    }

    public function test_several_expenses_of_its_activity_are_assigned_at_once(): void
    {
        $grant = $this->model($this->aGrant());
        $other = $this->aGrant($grant->activity_id, reference: '2026/99');
        $whole = $this->anEntry(cents: 1_000, concept: 'Carteles', activityId: $grant->activity_id);
        $part = $this->anEntry(cents: 5_000, concept: 'Trofeos', activityId: $grant->activity_id, grants: [$this->share($other, GrantShareKind::Spent, 2_000)]);
        $this->anEntry(cents: 700, concept: 'Ya imputado', activityId: $grant->activity_id, grants: [$this->share($other, GrantShareKind::Spent, 700)]);
        $this->anEntry(cents: 800, concept: 'De otra cosa');
        $this->anEntry(cents: 900, categoryId: $this->usual('Reintegro de subvenciones'), concept: 'Devuelto', activityId: $grant->activity_id);
        $this->anEntry(EntryKind::Income, 900, concept: 'Entradas', activityId: $grant->activity_id);

        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])
            ->mountAction(GrantActions::SPEND)
            ->assertMountedActionModalSee(['Carteles · 10,00 €', 'Trofeos · 30,00 €', 'De una entrada de 50,00 €'])
            ->assertMountedActionModalDontSee(['Ya imputado', 'De otra cosa', 'Devuelto', 'Entradas'])
            ->callMountedAction()
            ->assertHasFormErrors(['entries'])
            ->fillForm(['entries' => [$whole->id, $part->id]])
            ->callMountedAction()
            ->assertNotified('2 gastos imputados')
            ->assertSee('40,00 €')
            ->mountAction(GrantActions::SPEND)
            ->assertMountedActionModalSee('No hay gastos de esta actividad sin imputar');
        $this->assertSame(4_000, (int) TreasuryGrantShareModel::query()->where('grant_id', $grant->id)->sum('counted_cents'));
    }

    public function test_what_changes_with_the_dialog_open_is_told_and_nothing_assigned(): void
    {
        $grant = $this->model($this->aGrant());
        $entry = $this->anEntry(activityId: $grant->activity_id);
        $open = static fn () => Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->mountAction(GrantActions::SPEND)->fillForm(['entries' => [$entry->id]]);

        $page = $open();
        $this->editEntry($entry->id, $this->entryData(cents: 2_000, activityId: $grant->activity_id));
        $page->callMountedAction()->assertNotified('Alguno de los gastos ha cambiado mientras tenías el diálogo abierto y no se ha imputado ninguno. Vuelve a abrirlo para ver cómo están.');

        $page = $open();
        $this->editGrant($grant->id, $this->grantData($grant->activity_id, GrantStatus::Justified));
        $page->callMountedAction()->assertNotified(EntryActions::refusal(EntryRefusal::GrantUnavailable));

        $this->assertDatabaseCount('treasury_grant_shares', 0);
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertActionHidden(GrantActions::SPEND);
    }

    public function test_the_last_expense_gone_with_the_dialog_open_is_told(): void
    {
        $grant = $this->model($this->aGrant());
        $entry = $this->anEntry(activityId: $grant->activity_id);
        $page = Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->mountAction(GrantActions::SPEND)->fillForm(['entries' => [$entry->id]]);

        $this->deleteEntry($entry->id);

        $page->callMountedAction()
            ->assertNotified('Alguno de los gastos ha cambiado mientras tenías el diálogo abierto y no se ha imputado ninguno. Vuelve a abrirlo para ver cómo están.')
            ->assertActionMounted(GrantActions::SPEND);
    }

    public function test_with_nothing_to_assign_there_is_no_button_for_it(): void
    {
        $grant = $this->model($this->aGrant());
        $hasButton = static function () use ($grant): bool {
            $page = Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->mountAction(GrantActions::SPEND)->instance();

            return $page instanceof ViewTreasuryGrant && $page->getMountedAction()?->getModalSubmitAction() instanceof Action;
        };

        $this->assertFalse($hasButton());
        $this->anEntry(activityId: $grant->activity_id);
        $this->assertTrue($hasButton());
    }

    public function test_only_the_oldest_expenses_are_offered_and_it_is_said(): void
    {
        $grant = $this->model($this->aGrant());
        $model = TreasuryEntryModel::query()->findOrFail($this->anEntry(concept: 'El primero', activityId: $grant->activity_id)->id);
        $copies = array_map(static fn (int $number): array => [...$model->getAttributes(), 'id' => Str::uuid7()->toString(), 'occurred_on' => '2026-04-01', 'concept' => 'Copia '.$number], range(1, 100));
        TreasuryEntryModel::query()->insert($copies);
        $said = 'Se muestran los 100 más antiguos.';
        $open = static fn () => Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->mountAction(GrantActions::SPEND);

        $open()->assertMountedActionModalSee(['El primero', 'Copia 99 ', $said])->assertMountedActionModalDontSee('Copia 100 ');
        $this->deleteEntry($model->id);
        $open()->assertMountedActionModalSee('Copia 100 ')->assertMountedActionModalDontSee($said);
    }

    public function test_one_rejected_does_not_say_what_was_granted(): void
    {
        $grant = $this->aGrant();
        Livewire::test(ListTreasuryGrants::class)->assertSee('1.000,00 €');
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertSee('1.000,00 €');

        foreach ([GrantStatus::Rejected, GrantStatus::Requested] as $status) {
            $this->editGrant($grant->id, $this->grantData($grant->activityId, $status, ['granted' => Money::fromCents(100_000)]));
            Livewire::test(ListTreasuryGrants::class)->assertDontSee('1.000,00 €');
            Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertDontSee('1.000,00 €');
        }
    }

    public function test_one_is_deleted_with_the_box_ticked_only_while_nothing_is_shared_to_it(): void
    {
        $used = $this->model($this->aGrant());
        $this->anEntry(grants: [$this->share($this->entity($used), GrantShareKind::Spent, 1_000)]);
        $grant = $this->model($this->aGrant(reference: '2026/99'));
        $delete = TestAction::make(DeleteAction::class);

        $page = Livewire::test(ListTreasuryGrants::class)
            ->assertActionHidden($delete->table($used))
            ->callAction($delete->table($grant), ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);

        // Something is shared to it with the dialog open: it is said, never closed without a word
        $entry = $this->anEntry(grants: [$this->share($this->entity($grant), GrantShareKind::Spent, 1_000)]);
        $page->setActionData(['confirmation' => true])->callMountedAction()->assertNotified(GrantActions::refusal(GrantRefusal::HasShares));
        $this->assertModelExists($grant);

        $this->editEntry($entry->id, $this->entryData());
        Livewire::test(ListTreasuryGrants::class)->callAction($delete->table($grant), ['confirmation' => true]);
        $this->assertModelMissing($grant);
        Livewire::test(ListTreasuryGrants::class)->mountAction(ChangeHistory::DELETED_GRANTS)->assertMountedActionModalSee(['Subvención borrada', 'Organismo: Ayuntamiento → nada']);
    }

    public function test_closing_one_with_money_left_is_asked_with_how_much_there_is(): void
    {
        $grant = $this->aGrant();
        $this->receive($this->model($grant), 100_000);
        $this->anEntry(cents: 60_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 60_000)]);
        $status = static fn (): string => TreasuryGrantModel::query()->findOrFail($grant->id)->status;

        $page = Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])
            ->fillForm(['status' => GrantStatus::Closed->value])
            ->call('save')
            ->assertActionMounted('closeWithMoneyLeft')
            ->assertMountedActionModalSee(['Quedan 400,00 € sin gastar ni devolver', 'Lo que aún no haya contado cuenta en el primer ejercicio que siga abierto', 'tienen cuatro años', 'artículo 39 de la Ley 38/2003', 'de una comunidad autónoma o de una entidad privada'])
            ->assertMountedActionModalDontSee(['que ya contaba la apertura', 'por cobrar']);
        $this->assertSame(GrantStatus::Granted->value, $status());

        // Without the box nothing is closed
        $page->callMountedAction()->assertHasActionErrors(['confirmation' => 'accepted'])->assertActionMounted('closeWithMoneyLeft');
        $this->assertSame(GrantStatus::Granted->value, $status());

        // Somebody spends 100 € meanwhile: it is asked again with what there is now, and nothing is taken for it
        $this->anEntry(cents: 10_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 10_000)]);
        $page->setActionData(['confirmation' => true])->callMountedAction()
            ->assertActionMounted('closeWithMoneyLeft')
            ->assertMountedActionModalSee('Quedan 300,00 € sin gastar ni devolver')
            ->assertActionDataSet(['confirmation' => false]);
        $this->assertSame(GrantStatus::Granted->value, $status());

        $page->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors()->assertRedirect(TreasuryGrantResource::getUrl('view', ['record' => $grant->id]));
        $this->assertSame(GrantStatus::Closed->value, $status());
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertSee('Como está cerrada, en las cuentas ya no sale como deuda de la subvención.');
    }

    public function test_closing_one_with_nothing_left_is_not_asked(): void
    {
        $grant = $this->aGrant();
        $this->receive($this->model($grant), 100_000);
        $this->anEntry(cents: 100_000, activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 100_000)]);

        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])->fillForm(['status' => GrantStatus::Closed->value])->call('save')->assertActionNotMounted()->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_grants', ['id' => $grant->id, 'status' => GrantStatus::Closed->value]);
    }

    public function test_one_added_closed_is_asked_about_what_was_left_before_the_first_year(): void
    {
        $page = Livewire::test(CreateTreasuryGrant::class)
            ->fillForm(['granter' => 'Ayuntamiento', 'reference' => '2025/3', 'activity_id' => $this->anActivity()->id, 'status' => GrantStatus::Closed->value, 'granted' => '1000', 'granted_on' => '2025-10-01'])
            ->fillForm(['received_before' => '1000', 'spent_before' => '600'])
            ->call('create')
            ->assertActionMounted('closeWithMoneyLeft')
            ->assertMountedActionModalSee(['Quedan 400,00 € que ya contaba la apertura', 'Cerrar la subvención no cambia nada de ese dinero en las cuentas', 'tienen cuatro años'])
            ->assertMountedActionModalDontSee('sin gastar ni devolver');
        $this->assertDatabaseCount('treasury_grants', 0);

        $page->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseHas('treasury_grants', ['reference' => '2025/3', 'status' => GrantStatus::Closed->value]);
    }

    /** Nobody has what never came in, so nobody can claim it */
    public function test_what_is_still_to_be_collected_is_told_apart(): void
    {
        $title = 'Queda un cobro pendiente de esta subvención';
        $modal = fn (int $counts, int $toCome, int $countsToCome) => Livewire::test(EditTreasuryGrant::class, ['record' => $this->aGrant(reference: '2026/'.$toCome)->id])
            ->mountAction('closeWithMoneyLeft', ['counts' => $counts, 'of_the_opening' => 0, 'to_come' => $toCome, 'counts_to_come' => $countsToCome]);

        $modal(0, 40_000, 0)
            ->assertMountedActionModalSee([$title, 'Faltan por cobrar 400,00 € de la apertura', 'da de baja ese pendiente', 'Entiendo que ese cobro sigue pendiente'])
            ->assertMountedActionModalDontSee(['sin gastar ni devolver', 'cuatro años', 'cuentan como ingreso']);
        $modal(0, 40_001, 30_000)->assertMountedActionModalSee([$title, '300,00 € de ese cobro cuentan como ingreso'])->assertMountedActionModalDontSee('cuatro años');
        $modal(10_000, 40_002, 0)->assertMountedActionModalSee(['Quedan 100,00 € sin gastar ni devolver', 'cuatro años', 'Faltan por cobrar 400,02 € de la apertura'])->assertMountedActionModalDontSee($title);
    }

    public function test_one_changed_or_deleted_with_its_page_open_is_told(): void
    {
        $grant = $this->aGrant();
        $page = Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])->fillForm(['notes' => 'Mía']);
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['notes' => 'De otra persona']));
        $page->call('save')->assertNotified(GrantActions::refusal(GrantRefusal::ChangedMeanwhile));
        $this->assertDatabaseHas('treasury_grants', ['notes' => 'De otra persona']);

        $page = Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])->fillForm(['notes' => 'Mía']);
        $this->app->instance(TreasuryWriteLock::class, new MeanwhileWriteLock(static function () use ($grant): void {
            TreasuryGrantModel::query()->whereKey($grant->id)->delete();
        }));
        $page->call('save')->assertNotified(self::GONE);

        $other = $this->aGrant(reference: '2026/99');
        $page = Livewire::test(ViewTreasuryGrant::class, ['record' => $other->id]);
        app(GrantServiceInterface::class)->delete($other->id, null);
        $page->call('$refresh')->assertRedirect(TreasuryGrantResource::getUrl());
        Notification::assertNotified(self::GONE);
    }

    public function test_whoever_stops_managing_with_a_page_open_changes_nothing(): void
    {
        $grant = $this->aGrant();
        $entry = $this->anEntry(activityId: $grant->activityId);
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $create = Livewire::test(CreateTreasuryGrant::class)->fillForm(['granter' => 'Otro', 'reference' => '1', 'activity_id' => $grant->activityId]);
        $edit = Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])->fillForm(['notes' => 'Mía']);
        $spend = Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->mountAction(GrantActions::SPEND)->fillForm(['entries' => [$entry->id]]);
        $delete = Livewire::test(ListTreasuryGrants::class)->mountAction(TestAction::make(DeleteAction::class)->table($this->model($grant)))->fillForm(['confirmation' => true]);

        $this->stopManaging($user);
        $this->assertTrue(TreasuryGrantResource::canViewAny());

        $create->call('create')->assertForbidden();
        $edit->call('save')->assertForbidden();
        $spend->call('callMountedAction');
        $delete->call('callMountedAction');
        $this->assertDatabaseCount('treasury_grants', 1);
        $this->assertDatabaseHas('treasury_grants', ['id' => $grant->id, 'notes' => null]);
        $this->assertDatabaseCount('treasury_grant_shares', 0);
    }

    public function test_its_activity_shows_it_and_is_not_archived_until_it_is_over(): void
    {
        $grant = $this->aGrant();
        $activity = TreasuryActivityModel::query()->findOrFail($grant->activityId);

        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])
            ->assertSee(['Ayuntamiento · 2026/14', TreasuryGrantResource::getUrl('view', ['record' => $grant->id])])
            ->callAction(ActivityActions::ARCHIVE)
            ->assertNotified(ActivityActions::refusal(ActivityRefusal::HasOpenGrants));
        Livewire::test(ListTreasuryActivities::class)->assertActionHidden(TestAction::make(DeleteAction::class)->table($activity));

        $this->editGrant($grant->id, $this->grantData($activity->id, GrantStatus::Closed));
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->callAction(ActivityActions::ARCHIVE)->assertNotified('Actividad archivada');

        // Opened again, it needs its activity
        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])
            ->fillForm(['status' => 'granted'])
            ->call('save')
            ->assertHasFormErrors(['status' => GrantActions::refusal(GrantRefusal::ActivityArchived)]);
    }

    public function test_the_panel_search_finds_it_by_who_gives_it(): void
    {
        $grant = $this->aGrant();

        $results = TreasuryGrantResource::getGlobalSearchResults('ayuntam');
        $this->assertSame(['Ayuntamiento · 2026/14', TreasuryGrantResource::getUrl('view', ['record' => $grant->id])], [$results->first()?->title, $results->first()?->url]);
    }

    private function receive(TreasuryGrantModel $grant, int $cents): void
    {
        $this->anEntry(EntryKind::Income, $cents, categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($this->entity($grant), GrantShareKind::Received, $cents)]);
    }

    private function model(Grant $grant): TreasuryGrantModel
    {
        return TreasuryGrantModel::query()->findOrFail($grant->id);
    }

    private function entity(TreasuryGrantModel $grant): Grant
    {
        return new Grant($grant->id, $grant->granter, $grant->reference, $grant->activity_id, GrantStatus::Requested);
    }
}
