<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Payments\PaymentNotice;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingRefusal;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\CreateTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\CreateTreasuryPending;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\EditTreasuryPending;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\ListTreasuryPendings;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\ViewTreasuryPending;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\PendingActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * «Pendientes», and what an entry settles of them in its form
 */
final class TreasuryPendingResourceTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use FollowsPayments;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $before;

    private FiscalYear $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class, FiscalYearResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->before = $this->firstYear('2025-01-01');
        $this->now = app(FiscalYearServiceInterface::class)->openNext(null);
    }

    public function test_it_is_added_to_the_oldest_open_year(): void
    {
        $grant = $this->aGrant();

        Livewire::test(CreateTreasuryPending::class)
            ->assertSet('data.fiscal_year_id', $this->before->id)
            ->fillForm(['amount' => '90', 'concept' => 'Luz de diciembre', 'category_id' => $this->usual('Suministros'), 'grant_id' => $grant->id])
            // The activity of the grant is proposed
            ->assertSet('data.activity_id', $grant->activityId)
            ->call('create')
            ->assertHasNoFormErrors();

        $pending = TreasuryPendingModel::query()->sole();
        $this->assertSame([$this->before->id, 'payable', 9_000, $grant->id], [$pending->fiscal_year_id, $pending->direction, $pending->amount_cents, $pending->grant_id]);
        Livewire::test(ViewTreasuryPending::class, ['record' => $pending->id])->assertSee(['Luz de diciembre', 'Por pagar', 'Suministros', '90,00 €', 'Ayuntamiento · 2026/14']);
    }

    public function test_what_the_service_refuses_is_said(): void
    {
        $pending = $this->aPending($this->before);
        $page = Livewire::test(EditTreasuryPending::class, ['record' => $pending->id]);
        $this->anEntry(cents: 4_000, on: '2026-02-01', settles: $pending->id);

        $page->fillForm(['amount' => '30'])->call('save')->assertHasFormErrors(['amount' => PendingActions::refusal(PendingRefusal::SettledMore)]);

        $this->closed($this->before);
        $page->fillForm(['amount' => '95'])->call('save')->assertNotified(PendingActions::refusal(PendingRefusal::YearNotOpen));
        $this->assertSame(9_000, $pending->amount->cents);
        Livewire::test(EditTreasuryPending::class, ['record' => $pending->id])->assertForbidden();
    }

    public function test_paying_what_is_of_a_grant_proposes_to_share_it_to_that_grant(): void
    {
        $grant = $this->aGrant();
        $pending = $this->aPending($this->before, cents: 9_000, activityId: $grant->activityId, grantId: $grant->id);

        Livewire::test(CreateTreasuryEntry::class)
            ->set('data.settles_pending_id', $pending->id)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_grant_shares', ['grant_id' => $grant->id, 'kind' => 'spent', 'amount_cents' => 9_000]);
    }

    public function test_paying_it_in_the_form_of_an_entry_proposes_what_it_was_and_tells_the_difference(): void
    {
        $activity = $this->anActivity();
        $pending = $this->aPending($this->before, activityId: $activity->id);

        Livewire::test(CreateTreasuryEntry::class)
            ->assertSee('Cobra o paga un pendiente')
            ->set('data.settles_pending_id', $pending->id)
            ->assertSet('data.amount', '90,00')
            ->assertSet('data.concept', 'Luz de diciembre')
            ->assertSet('data.category_id', $this->usual('Suministros'))
            ->assertSet('data.activity_id', $activity->id)
            ->assertSee('Salda 90,00 € y quedan 0,00 €. No cuenta en el resultado')
            ->assertDontSee('Con esto queda saldado')
            ->set('data.amount', '85')
            ->assertSee('Salda 85,00 € y quedan 5,00 €')
            ->set('data.settles_whole', true)
            ->assertSee('cuenta la diferencia: +5,00 €')
            ->call('create')
            ->assertHasNoFormErrors();

        $entry = TreasuryEntryModel::query()->sole();
        $this->assertSame([-8_500, -9_000, 0], [$entry->effect_cents, $entry->settled_cents, $this->leftOf($pending->id)]);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->assertSee('Luz de diciembre · salda 90,00 € · cuenta en el ejercicio: +5,00 €');
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->assertSet('data.settles_whole', true)
            ->fillForm(['concept' => 'Luz'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(0, $this->leftOf($pending->id));
    }

    public function test_income_is_offered_only_what_was_to_be_collected(): void
    {
        $this->aPending($this->before);

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'income'])
            ->assertDontSee('Cobra o paga un pendiente');

        $this->aPending($this->before, PendingDirection::Receivable, 5_000, 'Patrocinio');
        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'income'])
            ->assertSee('Cobra o paga un pendiente');
    }

    /**
     * What the form says beforehand is what is stored, in the two cases where what is left has grown
     */
    public function test_an_entry_edited_settles_what_it_was_told_it_would(): void
    {
        $fees = $this->aPending($this->before, PendingDirection::Receivable, 10_000, 'Cuotas de 2025');
        $entries = array_map(fn (string $on): string => $this->anEntry(EntryKind::Income, 4_000, $on, settles: $fees->id)->id, ['2026-02-01', '2026-02-02', '2026-02-03']);
        $this->deleteEntry($entries[0]);
        Livewire::test(EditTreasuryEntry::class, ['record' => $entries[2]])
            ->assertSee('Salda 40,00 € y quedan 20,00 €. No cuenta')
            ->fillForm(['notes' => 'De enero'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([4_000, 2_000], [TreasuryEntryModel::query()->findOrFail($entries[2])->settled_cents, $this->leftOf($fees->id)]);

        $light = $this->aPending($this->before);
        $entry = $this->anEntry(cents: 8_500, on: '2026-02-01', settles: $light->id, whole: true);
        TreasuryPendingModel::query()->findOrFail($light->id)->update(['amount_cents' => 10_000]);
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->assertSee('Salda 100,00 € y quedan 0,00 €')
            ->fillForm(['notes' => 'De enero'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([-10_000, 0], [TreasuryEntryModel::query()->findOrFail($entry->id)->settled_cents, $this->leftOf($light->id)]);
    }

    public function test_choosing_another_one_takes_back_what_the_first_one_wrote_but_what_was_touched(): void
    {
        $grant = $this->aGrant();
        $first = $this->aPending($this->before, cents: 9_000, activityId: $grant->activityId, grantId: $grant->id);
        $second = $this->aPending($this->before, cents: 4_000, concept: 'Imprenta', categoryId: $this->usual('Publicidad e imprenta'));

        $page = Livewire::test(CreateTreasuryEntry::class)
            ->set('data.settles_pending_id', $first->id)
            ->assertCount('data.grants', 1)
            ->set('data.concept', 'Lo que escribí')
            ->set('data.settles_pending_id', $second->id)
            ->assertSet('data.amount', '40,00')
            ->assertSet('data.concept', 'Lo que escribí')
            ->assertSet('data.category_id', $this->usual('Publicidad e imprenta'))
            ->assertSet('data.activity_id', null)
            ->assertCount('data.grants', 0);
        $page->set('data.settles_pending_id', null)->assertSet('data.amount', null)->assertSet('data.category_id', null);
    }

    public function test_only_what_an_earlier_year_left_is_offered(): void
    {
        $pending = $this->aPending($this->before);
        $this->aPending($this->now, concept: 'De 2026');

        Livewire::test(CreateTreasuryEntry::class)
            ->assertFormFieldExists('settles_pending_id', static fn (Select $field): bool => array_keys($field->getOptions()) === [$pending->id])
            ->set('data.occurred_on', '2025-12-31')
            ->assertDontSee('Cobra o paga un pendiente');
    }

    public function test_it_is_said_when_somebody_settled_a_part_meanwhile(): void
    {
        $pending = $this->aPending($this->before);
        $page = Livewire::test(CreateTreasuryEntry::class)->set('data.settles_pending_id', $pending->id);
        $this->anEntry(cents: 6_000, on: '2026-02-01', settles: $pending->id);

        $page->call('create')->assertHasNoFormErrors()->assertNotified('Esta entrada salda 30,00 €, y no 90,00 €');
    }

    public function test_an_automatic_one_is_linked_from_its_own_form(): void
    {
        InMemoryPaymentSource::install($this->app);
        $this->editAccount($this->entryData()->accountId, new AccountDataDTO('Otro banco', AccountType::Bank));
        $this->accountsForPayments();
        $this->followPayments();
        $this->paid(3_000, '2026-01-10');
        $this->announce(PaymentNotice::Recorded);
        $pending = $this->aPending($this->before, PendingDirection::Receivable, 10_000, 'Cuotas de 2025');

        Livewire::test(EditTreasuryEntry::class, ['record' => $this->theEntry()->id])
            ->set('data.settles_pending_id', $pending->id)
            ->assertSee('Salda 30,00 € y quedan 70,00 €')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([3_000, 7_000], [$this->theEntry()->settled_cents, $this->leftOf($pending->id)]);
    }

    public function test_the_history_of_one_of_the_opening_says_where_it_is_told(): void
    {
        $this->correct($this->opening([$this->entryData()->accountId => 10_000], pendings: [$this->pending(PendingDirection::Receivable, 'Rifa', 5_000)]));

        Livewire::test(ViewTreasuryPending::class, ['record' => TreasuryPendingModel::query()->sole()->id])
            ->mountAction(ChangeHistory::PENDING)
            ->assertMountedActionModalSee('Lo que viene de la apertura se cambia allí');
    }

    public function test_a_pending_of_the_same_year_is_refused_on_a_notice(): void
    {
        $pending = $this->aPending($this->before);

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['occurred_on' => '2025-12-31', 'settles_pending_id' => $pending->id, 'amount' => '90', 'category_id' => $this->usual('Suministros'), 'concept' => 'Luz'])
            ->call('create')
            ->assertNotified(EntryActions::refusal(EntryRefusal::PendingNotYet));

        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_entries_already_there_are_linked_from_it(): void
    {
        $pending = $this->aPending($this->before, PendingDirection::Receivable, 5_000, 'Cuotas de 2025');
        $entries = array_map(fn (int $cents): string => $this->anEntry(EntryKind::Income, $cents, '2026-02-01')->id, [2_000, 3_000, 1_000]);
        $inItsYear = $this->anEntry(EntryKind::Income, 2_000, '2025-02-01', concept: 'De entonces');
        $settle = TestAction::make(PendingActions::SETTLE)->table(TreasuryPendingModel::query()->findOrFail($pending->id));

        $list = Livewire::test(ListTreasuryPendings::class)
            ->mountAction($settle)
            ->assertMountedActionModalSee('01/02/2026 · Un apunte · 20,00 €')
            ->assertMountedActionModalDontSee($inItsYear->concept)
            ->fillForm(['entries' => $entries])
            ->callMountedAction()
            ->assertNotified('Has elegido más entradas de las que hacen falta: con las primeras ya queda saldado. No se ha vinculado ninguna.');
        $list->fillForm(['entries' => array_slice($entries, 0, 2)])->callMountedAction()->assertNotified('2 entradas vinculadas.');

        $this->assertSame(0, $this->leftOf($pending->id));
        Livewire::test(ViewTreasuryPending::class, ['record' => $pending->id])->assertSee(['01/02/2026 · Un apunte', '-20,00 €', '-30,00 €']);
    }

    public function test_it_is_given_up_and_that_is_undone(): void
    {
        $pending = $this->aPending($this->before, PendingDirection::Receivable, 5_000, 'Patrocinio');
        $view = Livewire::test(ViewTreasuryPending::class, ['record' => $pending->id])
            ->assertActionHidden(PendingActions::UNDO_WRITE_OFF)
            ->mountAction(PendingActions::WRITE_OFF)
            ->assertMountedActionModalSee('Contará como gasto en el ejercicio que elijas')
            ->fillForm(['category_id' => $this->usual('Otros gastos'), 'reason' => 'Cerró la empresa'])
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation'])
            ->fillForm(['confirmation' => true])
            ->callMountedAction()
            ->assertNotified('Pendiente dado de baja')
            ->assertSee('Dado de baja: Cerró la empresa');

        $this->assertSame(0, $this->leftOf($pending->id));
        $view->assertActionHidden(PendingActions::WRITE_OFF)->callAction(PendingActions::UNDO_WRITE_OFF)->assertNotified('Baja deshecha');
        $this->assertSame(5_000, $this->leftOf($pending->id));
    }

    public function test_without_a_later_open_year_it_says_why_it_is_not_given_up(): void
    {
        $pending = $this->aPending($this->now);

        Livewire::test(ViewTreasuryPending::class, ['record' => $pending->id])
            ->mountAction(PendingActions::WRITE_OFF)
            ->assertNotified(PendingActions::refusal(PendingRefusal::WriteOffYear));
    }

    public function test_the_list_shows_what_is_left_and_deletes_only_what_nobody_settled(): void
    {
        $settled = $this->aPending($this->before, concept: 'Imprenta');
        $this->anEntry(cents: 9_000, on: '2026-02-01', settles: $settled->id);
        $left = $this->aPending($this->before);
        [$imprenta, $luz] = array_map(static fn (string $id): TreasuryPendingModel => TreasuryPendingModel::query()->findOrFail($id), [$settled->id, $left->id]);

        $list = Livewire::test(ListTreasuryPendings::class)
            ->assertCanSeeTableRecords([$luz])
            ->assertCanNotSeeTableRecords([$imprenta])
            ->filterTable('situation', 'settled')
            ->assertCanSeeTableRecords([$imprenta])
            ->assertCanNotSeeTableRecords([$luz])
            ->filterTable('situation', null);

        // On a list of its own: Filament remembers what it decided for a row
        $other = Livewire::test(ListTreasuryPendings::class)->instance();
        $this->assertInstanceOf(ListTreasuryPendings::class, $other);
        $this->assertTrue($other->getTable()->getAction('delete')?->record($imprenta)->isHidden());
        $list->callAction(TestAction::make(DeleteAction::class)->table($luz), ['confirmation' => true])->assertHasNoActionErrors();
        $this->assertSame([$settled->id], TreasuryPendingModel::query()->pluck('id')->all());
    }

    public function test_whoever_only_looks_changes_nothing(): void
    {
        $pending = $this->aPending($this->before);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        Livewire::test(ViewTreasuryPending::class, ['record' => $pending->id])
            ->assertOk()
            ->assertActionHidden(PendingActions::SETTLE)
            ->assertActionHidden(PendingActions::WRITE_OFF)
            ->assertActionHidden('edit')
            ->assertActionHidden('delete');
        Livewire::test(CreateTreasuryPending::class)->assertForbidden();
        Livewire::test(EditTreasuryPending::class, ['record' => $pending->id])->assertForbidden();
    }

    public function test_the_ledger_still_adds_up_what_was_paid(): void
    {
        $this->anEntry(cents: 8_500, on: '2026-02-01', settles: $this->aPending($this->before)->id, whole: true);

        Livewire::test(ListTreasuryEntries::class)->assertSee('Gastos: 85,00 €');
    }
}
