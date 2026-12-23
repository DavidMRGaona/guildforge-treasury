<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use LogicException;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\RecordLink;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\CreateTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\EditTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ListTreasuryActivities;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ViewTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\CreateTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Support\ActivityActions;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use Modules\Treasury\Tests\Support\ReadsNotices;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Asociación → Tesorería → Actividades», and the activity in the ledger
 */
final class TreasuryActivityResourceTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsNotices;

    private const string GONE = 'La actividad ya no existe: alguien la ha borrado.';

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->firstYear();
    }

    public function test_it_sits_under_the_treasury(): void
    {
        $this->assertSame(PanelNavigationGroup::Association->getLabel(), TreasuryActivityResource::getNavigationGroup());
        $this->assertSame('Tesorería', TreasuryActivityResource::getNavigationParentItem());
        $this->assertSame('Actividades', TreasuryActivityResource::getNavigationLabel());
    }

    public function test_every_refusal_and_change_has_its_text(): void
    {
        $texts = [
            'entries.refusals.activity_unavailable',
            ...array_map(static fn (ActivityRefusal $refusal): string => 'activities.refusals.'.$refusal->value, ActivityRefusal::cases()),
            ...array_map(static fn (string $action): string => 'history.actions.activity.'.$action, ['created', 'updated', 'archived', 'recovered', 'deleted']),
            ...array_map(static fn (string $field): string => 'history.fields.'.$field, ['activity', 'activity_name', 'description', 'starts_on', 'ends_on', 'link']),
        ];

        foreach (['es', 'en'] as $locale) {
            foreach ($texts as $text) {
                $this->assertTrue(app('translator')->hasForLocale('treasury::messages.'.$text, $locale), $locale.' '.$text);
            }
        }
    }

    public function test_without_a_permission_it_stays_out_of_reach(): void
    {
        $activity = $this->anActivity();
        $this->actingAs($this->userWith());

        Livewire::test(ListTreasuryActivities::class)->assertForbidden();
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertForbidden();
        Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function onlySee(): array
    {
        return ['seeing' => [TreasuryPermissions::VIEW_ANY], 'closing' => [TreasuryPermissions::CLOSE]];
    }

    #[DataProvider('onlySee')]
    public function test_whoever_does_not_manage_them_only_looks(string $permission): void
    {
        $activity = $this->model($this->anActivity());
        $this->actingAs($this->userWith($permission));

        Livewire::test(ListTreasuryActivities::class)->assertCanSeeTableRecords([$activity])
            ->assertActionHidden(TestAction::make(ActivityActions::ARCHIVE)->table($activity))
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($activity));
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertOk()->assertSee('Jornadas 2026');
        Livewire::test(CreateTreasuryActivity::class)->assertForbidden();
        Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->assertForbidden();
    }

    public function test_one_is_added_linked_to_an_event(): void
    {
        $event = EventModel::factory()->published()->create(['title' => 'Jornadas de rol', 'start_date' => '2026-05-02 10:00:00', 'end_date' => '2026-05-02 20:00:00']);

        Livewire::test(CreateTreasuryActivity::class)
            ->assertFormFieldHidden('link_id')
            ->fillForm(['name' => ' Jornadas 2026 ', 'starts_on' => '2026-05-02', 'ends_on' => '2026-05-03', 'link_type' => 'event'])
            ->fillForm(['link_id' => $event->id])
            ->call('create')
            ->assertHasNoFormErrors();

        $activity = TreasuryActivityModel::query()->sole();
        $this->assertSame(['Jornadas 2026', 'event', $event->id], [$activity->name, $activity->link_type, $activity->link_id]);
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertSee(['Evento: Jornadas de rol · 02/05/2026', 'Del 02/05/2026 al 03/05/2026']);
    }

    public function test_what_is_not_valid_is_said_beside_its_field(): void
    {
        $this->anActivity('Torneo');
        $draft = EventModel::factory()->draft()->create();

        Livewire::test(CreateTreasuryActivity::class)
            ->fillForm(['name' => "\u{00A0}", 'starts_on' => '2026-05-02', 'ends_on' => '2026-05-01'])
            ->call('create')
            ->assertHasFormErrors(['name', 'ends_on' => 'No puede terminar antes de empezar.'])
            ->fillForm(['name' => 'TORNEO', 'ends_on' => null])
            ->call('create')
            ->assertHasFormErrors(['name' => 'Ya hay otra actividad con este nombre.'])
            // A draft whoever manages the treasury may not see
            ->fillForm(['name' => 'Otra', 'link_type' => 'event'])
            ->fillForm(['link_id' => $draft->id])
            ->call('create')
            ->assertHasFormErrors(['link_id']);
        $this->assertDatabaseCount('treasury_activities', 1);
    }

    public function test_a_link_that_is_not_there_any_more_is_kept_until_it_is_changed(): void
    {
        $event = EventModel::factory()->published()->create(['title' => 'Jornadas de rol']);
        $activity = $this->anActivity();
        $this->editActivity($activity->id, new ActivityDataDTO('Jornadas 2026', link: new RecordLink('event', $event->id)));
        $event->delete();

        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertSee('Registro no disponible')->assertDontSee('Jornadas de rol');
        $page = Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->fillForm(['description' => 'En mayo'])->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_activities', ['description' => 'En mayo', 'link_id' => $event->id]);
        $page->assertRedirect(TreasuryActivityResource::getUrl('view', ['record' => $activity->id]));

        Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->fillForm(['link_type' => null])->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_activities', ['id' => $activity->id, 'link_type' => null, 'link_id' => null]);
    }

    public function test_the_list_says_what_each_one_costs_and_leaves_out_the_archived(): void
    {
        $activity = $this->model($this->anActivity());
        $archived = $this->model($this->anActivity('Torneo'));
        $this->anEntry(EntryKind::Income, 10_000, activityId: $activity->id);
        $this->anEntry(cents: 12_550, activityId: $activity->id);
        $this->anEntry(cents: 99_900);
        app(ActivityServiceInterface::class)->archive($archived->id, null);

        Livewire::test(ListTreasuryActivities::class)
            ->assertCanSeeTableRecords([$activity])
            ->assertCanNotSeeTableRecords([$archived])
            ->assertSee(['100,00 €', '125,50 €', '-25,50 €'])
            ->filterTable('is_archived', '1')
            ->assertCanSeeTableRecords([$archived])
            ->assertCanNotSeeTableRecords([$activity]);
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertSee(['100,00 €', '125,50 €', '-25,50 €']);
    }

    public function test_a_reversal_takes_from_what_the_activity_cost(): void
    {
        $activity = $this->model($this->anActivity());
        $entry = $this->anEntry(cents: 12_550, activityId: $activity->id);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved(app(FiscalYearRepositoryInterface::class)->first() ?? throw new LogicException('There is one'));
        $this->travelTo('2027-02-15 10:00:00');
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-02-01'), Money::fromCents(2_550), 'De más', 'Era menos'));

        Livewire::test(ListTreasuryActivities::class)->assertSee(['100,00 €', '-100,00 €'])->assertDontSee(['125,50 €', '25,50 €']);
        // Its page also says what there has been in each year
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->assertSee(['100,00 €', '-100,00 €', '-125,50 €', '-25,50 €']);
    }

    public function test_one_is_archived_and_recovered(): void
    {
        $activity = $this->model($this->anActivity());

        Livewire::test(ListTreasuryActivities::class)
            ->assertActionHidden(TestAction::make(ActivityActions::RECOVER)->table($activity))
            ->callAction(TestAction::make(ActivityActions::ARCHIVE)->table($activity))
            ->assertNotified('Actividad archivada');
        $this->assertTrue($activity->refresh()->isArchived());
        Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->assertForbidden();

        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])
            ->assertActionHidden('edit')
            ->assertActionHidden(ActivityActions::ARCHIVE)
            ->callAction(ActivityActions::RECOVER)
            ->assertNotified('Actividad recuperada')
            ->assertActionVisible('edit');
        $this->assertFalse($activity->refresh()->isArchived());
    }

    public function test_one_is_deleted_with_the_box_ticked_only_while_it_has_no_entries(): void
    {
        $used = $this->model($this->anActivity('Usada'));
        $this->anEntry(activityId: $used->id);
        $activity = $this->model($this->anActivity());
        $delete = TestAction::make(DeleteAction::class);

        $page = Livewire::test(ListTreasuryActivities::class)
            ->assertActionHidden($delete->table($used))
            ->callAction($delete->table($activity), ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        $this->assertModelExists($activity);

        // Somebody enters something of it with the dialog open: it is said, never closed without a word
        $entry = $this->anEntry(activityId: $activity->id);
        $page->setActionData(['confirmation' => true])->callMountedAction()->assertNotified('Tiene entradas en el libro: no se puede borrar. Archívala.');
        $this->assertModelExists($activity);

        $this->editEntry($entry->id, $this->entryData());
        Livewire::test(ListTreasuryActivities::class)->callAction($delete->table($activity), ['confirmation' => true]);
        $this->assertModelMissing($activity);
        Livewire::test(ListTreasuryActivities::class)->mountAction(ChangeHistory::DELETED_ACTIVITIES)->assertMountedActionModalSee(['Actividad borrada', 'Nombre: Jornadas 2026 → nada']);
    }

    public function test_the_history_tells_the_link_by_its_title(): void
    {
        $event = EventModel::factory()->published()->create(['title' => 'Jornadas de rol', 'start_date' => '2026-05-02 10:00:00', 'end_date' => '2026-05-02 20:00:00']);
        $activity = $this->anActivity();
        $this->editActivity($activity->id, new ActivityDataDTO('Jornadas 2026', link: new RecordLink('event', $event->id)));

        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])
            ->mountAction(ChangeHistory::ACTIVITY)
            ->assertMountedActionModalSee(['Actividad añadida', 'En la web: nada → Evento: Jornadas de rol · 02/05/2026']);
    }

    public function test_only_whoever_sees_the_drafts_of_the_site_reads_the_title_of_one(): void
    {
        $event = EventModel::factory()->draft()->create(['title' => 'Jornadas secretas']);
        $link = ['link_type' => 'event', 'link_id' => $event->id];
        $sees = $this->userWith(TreasuryPermissions::MANAGE, 'events.view_any');
        $manages = $this->userWith(TreasuryPermissions::MANAGE);
        $activity = app(ActivityServiceInterface::class)->create(new ActivityDataDTO('Jornadas 2026'), $sees->id);
        $this->editActivity($activity->id, new ActivityDataDTO('Jornadas 2026', link: new RecordLink('event', $event->id)), $sees->id);

        $this->actingAs($sees);
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])
            ->assertSee('Jornadas secretas')
            ->mountAction(ChangeHistory::ACTIVITY)
            ->assertMountedActionModalSee('Jornadas secretas');

        $this->actingAs($manages);
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])
            ->assertSee('Registro no disponible')
            ->assertDontSee('Jornadas secretas')
            ->mountAction(ChangeHistory::ACTIVITY)
            ->assertMountedActionModalSee('Registro no disponible')
            ->assertMountedActionModalDontSee('Jornadas secretas');
        Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])
            ->assertSee('Registro no disponible')
            ->assertDontSee('Jornadas secretas')
            ->fillForm(['description' => 'En mayo'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_activities', ['id' => $activity->id, 'description' => 'En mayo', ...$link]);
        Livewire::test(CreateTreasuryActivity::class)->fillForm(['name' => 'Otra', 'link_type' => 'event'])->fillForm(['link_id' => $event->id])->call('create')->assertHasFormErrors(['link_id']);
    }

    public function test_a_link_changed_with_the_page_open_is_told_as_a_change(): void
    {
        $draft = EventModel::factory()->draft()->create();
        $sees = $this->userWith(TreasuryPermissions::MANAGE, 'events.view_any');
        $activity = $this->anActivity();

        foreach ([null, new RecordLink('event', EventModel::factory()->published()->create()->id)] as $meanwhile) {
            $this->editActivity($activity->id, new ActivityDataDTO('Jornadas 2026', link: new RecordLink('event', $draft->id)), $sees->id);
            $page = Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->fillForm(['description' => 'En mayo']);
            $this->editActivity($activity->id, new ActivityDataDTO('Jornadas 2026', link: $meanwhile));

            $page->call('save')->assertHasNoFormErrors()->assertNotified(ActivityActions::refusal(ActivityRefusal::ChangedMeanwhile));
        }

        $this->assertDatabaseHas('treasury_activities', ['id' => $activity->id, 'description' => null]);
    }

    public function test_a_dialog_of_a_row_says_what_became_of_it_though_the_filter_leaves_it_out(): void
    {
        $activity = $this->model($this->anActivity());
        $list = Livewire::test(ListTreasuryActivities::class)->mountAction(TestAction::make(DeleteAction::class)->table($activity));
        app(ActivityServiceInterface::class)->archive($activity->id, null);
        $this->anEntry();
        TreasuryEntryModel::query()->update(['activity_id' => $activity->id]);

        $list->setActionData(['confirmation' => true])->callMountedAction()->assertNotified(ActivityActions::refusal(ActivityRefusal::HasEntries));
        $this->assertModelExists($activity);
    }

    public function test_a_page_left_open_undoes_nothing_and_says_when_it_was_archived(): void
    {
        $activity = $this->anActivity();
        $older = Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id]);
        $this->editActivity($activity->id, new ActivityDataDTO('De otra persona'));
        $older->fillForm(['name' => 'Mía'])->call('save')->assertNotified('Alguien ha cambiado la actividad mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo está.');

        $open = Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id]);
        app(ActivityServiceInterface::class)->archive($activity->id, null);
        $open->fillForm(['name' => 'Mía'])->call('save')->assertNotified('La actividad está archivada y no se ha guardado nada. Recupérala antes de cambiarla.');
        $this->assertDatabaseHas('treasury_activities', ['name' => 'De otra persona']);
    }

    public function test_one_deleted_meanwhile_is_told(): void
    {
        $service = app(ActivityServiceInterface::class);
        $activity = $this->anActivity();
        $this->app->instance(TreasuryWriteLock::class, new MeanwhileWriteLock(static fn () => $service->delete($activity->id, null)));
        Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->fillForm(['name' => 'Otra'])->call('save');
        $this->assertSame([self::GONE], $this->notices());
        $this->app->forgetInstance(TreasuryWriteLock::class);

        $activity = $this->anActivity('Torneo');
        $page = Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id]);
        $service->delete($activity->id, null);
        $page->call('save')->assertRedirect(TreasuryActivityResource::getUrl());
        Notification::assertNotified(self::GONE);

        $activity = $this->model($this->anActivity('Torneo'));
        $list = Livewire::test(ListTreasuryActivities::class)->mountAction(TestAction::make(ActivityActions::ARCHIVE)->table($activity));
        $service->delete($activity->id, null);
        $list->call('callMountedAction')->assertNotified(self::GONE);
    }

    public function test_whoever_stops_managing_with_a_page_open_changes_nothing(): void
    {
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $activity = $this->model($this->anActivity());
        $edit = Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->fillForm(['name' => 'Otra']);
        $archive = Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->mountAction(ActivityActions::ARCHIVE);
        $delete = Livewire::test(ListTreasuryActivities::class)->mountAction(TestAction::make(DeleteAction::class)->table($activity))->setActionData(['confirmation' => true]);
        $this->stopManaging($user);

        $edit->call('save');
        $archive->call('callMountedAction');
        $delete->call('callMountedAction');
        $this->assertDatabaseHas('treasury_activities', ['id' => $activity->id, 'name' => 'Jornadas 2026', 'is_archived' => false]);
    }

    public function test_a_read_only_impersonation_reads_the_history_and_changes_nothing(): void
    {
        $activity = $this->model($this->anActivity());
        $actor = $this->userWith(TreasuryPermissions::MANAGE);
        $actor->forceFill(['display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $actor, ImpersonationMode::ReadOnly, 'log-id');
        $refused = __('filament.impersonation_read_only.refused', ['name' => 'Marta']);

        Livewire::test(CreateTreasuryActivity::class)->fillForm(['name' => 'Otra'])->call('create')->assertNotified($refused);
        Livewire::test(EditTreasuryActivity::class, ['record' => $activity->id])->fillForm(['name' => 'Otra'])->call('save')->assertNotified($refused);
        Livewire::test(ListTreasuryActivities::class)->callAction(TestAction::make(ActivityActions::ARCHIVE)->table($activity))->assertNotified($refused);
        Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])->mountAction(ChangeHistory::ACTIVITY)->assertMountedActionModalSee('Actividad añadida');
        $this->assertDatabaseHas('treasury_activities', ['id' => $activity->id, 'name' => 'Jornadas 2026', 'is_archived' => false]);
    }

    public function test_an_entry_says_which_activity_it_is_of(): void
    {
        $activity = $this->anActivity();
        $archived = $this->anActivity('Torneo');
        app(ActivityServiceInterface::class)->archive($archived->id, null);

        Livewire::test(CreateTreasuryEntry::class)
            ->assertFormFieldVisible('activity_id')
            ->fillForm(['kind' => 'transfer'])
            ->assertFormFieldHidden('activity_id')
            ->fillForm(['kind' => 'expense'])
            ->fillForm(['amount' => '10', 'category_id' => $this->usual('Alquiler del local'), 'activity_id' => $archived->id, 'concept' => 'Sala'])
            ->call('create')
            ->assertHasFormErrors(['activity_id'])
            ->fillForm(['activity_id' => $activity->id])
            ->call('create')
            ->assertHasNoFormErrors();

        $entry = TreasuryEntryModel::query()->sole();
        $this->assertSame($activity->id, $entry->activity_id);
        Livewire::test(ListTreasuryEntries::class)->assertSee('Jornadas 2026');

        // Archived while the form was open: said beside the field, and the one it had is kept
        $page = Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id]);
        app(ActivityServiceInterface::class)->archive($activity->id, null);
        $page->fillForm(['amount' => '20'])->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_entries', ['amount_cents' => 2_000, 'activity_id' => $activity->id]);
    }

    public function test_the_activity_goes_with_the_type_of_an_entry_only_where_it_makes_no_sense(): void
    {
        $activity = $this->anActivity();
        $cash = $this->anAccount('Caja', AccountType::Cash);
        $entry = $this->anEntry(activityId: $activity->id);

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->fillForm(['kind' => 'income'])
            ->assertFormSet(['activity_id' => $activity->id, 'category_id' => null])
            ->fillForm(['category_id' => $this->usual('Donaciones')])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'kind' => 'income', 'activity_id' => $activity->id]);

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->fillForm(['kind' => 'transfer'])
            ->fillForm(['to_account_id' => $cash->id])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'kind' => 'transfer', 'activity_id' => null]);
    }

    public function test_the_ledger_is_filtered_by_activity_from_its_page_whatever_the_year(): void
    {
        $activity = $this->anActivity();
        $of = TreasuryEntryModel::query()->findOrFail($this->anEntry(activityId: $activity->id)->id);
        $other = TreasuryEntryModel::query()->findOrFail($this->anEntry()->id);
        app(ActivityServiceInterface::class)->archive($activity->id, null);

        $ledger = Livewire::test(ListTreasuryEntries::class)
            ->filterTable('activity_id', $activity->id)
            ->assertCanSeeTableRecords([$of])
            ->assertCanNotSeeTableRecords([$other])
            ->assertSee('Gastos: 10,00 €')
            ->instance();
        $this->assertInstanceOf(ListTreasuryEntries::class, $ledger);
        $filter = $ledger->getTable()->getFilter('activity_id');
        $this->assertInstanceOf(SelectFilter::class, $filter);
        $this->assertSame([$activity->id => 'Jornadas 2026 (archivada)'], $filter->getOptions());

        parse_str((string) parse_url(TreasuryEntryResource::urlOfActivity($activity->id), PHP_URL_QUERY), $query);
        $list = Livewire::withQueryParams($query)->test(ListTreasuryEntries::class)->assertCanSeeTableRecords([$of])->assertCanNotSeeTableRecords([$other]);
        $this->assertInstanceOf(ListTreasuryEntries::class, $list->instance());
        $this->assertEmpty($list->instance()->getTableFilterState('fiscal_year_id')['value'] ?? null);
    }

    public function test_a_longer_list_asks_the_database_no_more(): void
    {
        $queries = static function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListTreasuryActivities::class)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->anActivity();
        $queries();
        $short = $queries();
        foreach (['Dos', 'Tres', 'Cuatro'] as $name) {
            $this->anEntry(activityId: $this->anActivity($name)->id);
        }

        $this->assertSame($short, $queries());
    }

    private function model(Activity $activity): TreasuryActivityModel
    {
        return TreasuryActivityModel::query()->findOrFail($activity->id);
    }
}
