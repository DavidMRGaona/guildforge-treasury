<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\CreateTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The grants in the ledger: in the form of an entry, its filters and its reversals
 */
final class EntryGrantsTest extends ModuleTestCase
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
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryGrantResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        Repeater::fake();
    }

    public function test_choosing_a_grant_proposes_the_rest_of_the_amount_and_its_activity(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $other = $this->aGrant($grant->activityId, reference: '2026/99');

        $page = Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['amount' => '100', 'category_id' => $this->usual('Alquiler del local'), 'concept' => 'Local'])
            ->set('data.grants', [['grant_id' => null, 'kind' => 'spent', 'amount' => null]])
            ->set('data.grants.0.grant_id', $grant->id)
            ->assertSet('data.grants.0.amount', '100,00')
            ->assertSet('data.activity_id', $grant->activityId)
            ->set('data.grants.0.amount', '60')
            ->set('data.grants.1', ['grant_id' => null, 'kind' => 'spent', 'amount' => null])
            ->set('data.grants.1.grant_id', $other->id)
            ->assertSet('data.grants.1.amount', '40,00');

        $page->call('create')->assertHasNoFormErrors();
        $this->assertSame([6_000, 4_000], TreasuryGrantShareModel::query()->orderBy('id')->pluck('amount_cents')->all());
        $entry = TreasuryEntryModel::query()->sole();
        $this->assertSame($grant->activityId, $entry->activity_id);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->assertSee(['Ayuntamiento · 2026/14: 60,00 € (gasto)', 'Ayuntamiento · 2026/99: 40,00 € (gasto)']);
    }

    public function test_what_goes_to_the_category_of_repayments_is_proposed_as_one(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['amount' => '50', 'category_id' => $this->usual('Reintegro de subvenciones'), 'concept' => 'Devolución'])
            ->set('data.grants', [['grant_id' => null, 'kind' => 'spent', 'amount' => null]])
            ->set('data.grants.0.grant_id', $grant->id)
            ->assertSet('data.grants.0.kind', 'repaid')
            ->assertSet('data.activity_id', null)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_grant_shares', ['kind' => 'repaid', 'amount_cents' => 5_000]);
    }

    public function test_income_is_of_a_grant_only_in_its_category(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $category = $this->usual('Subvenciones de la actividad');

        $page = Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'income', 'amount' => '50', 'concept' => 'Primer pago'])
            ->fillForm(['category_id' => $this->usual('Donaciones')])
            ->assertDontSee('Imputar a una subvención')
            ->fillForm(['category_id' => $category])
            ->assertSee('Imputar a una subvención')
            ->fillForm(['grants' => [['grant_id' => $grant->id, 'amount' => '50']]])
            // Moved to another category, it stays in sight and is refused
            ->fillForm(['category_id' => $this->usual('Donaciones')])
            ->call('create')
            ->assertNotified(EntryActions::refusal(EntryRefusal::GrantCategory));
        $page->fillForm(['category_id' => $category])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_grant_shares', ['kind' => 'received', 'amount_cents' => 5_000]);
    }

    public function test_without_grants_there_is_nothing_to_say_of_them(): void
    {
        $this->firstYear();
        $this->aGrant(status: GrantStatus::Requested);

        Livewire::test(CreateTreasuryEntry::class)->assertDontSee('Imputar a una subvención');
    }

    public function test_lowering_the_amount_below_what_is_shared_is_told_beside_it(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $entry = $this->anEntry(grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->assertFormSet(['grants' => [['grant_id' => $grant->id, 'kind' => 'spent', 'name' => $grant->label(), 'amount' => '10,00']]])
            ->fillForm(['amount' => '8'])
            ->call('save')
            ->assertHasFormErrors(['amount' => EntryActions::refusal(EntryRefusal::SharedTooMuch)])
            ->fillForm(['grants' => [['grant_id' => $grant->id, 'kind' => 'spent', 'amount' => '8']]])
            ->call('save')
            ->assertHasNoFormErrors();

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(ChangeHistory::ENTRY)
            ->assertMountedActionModalSee(['Importe: 10,00 € → 8,00 €', 'Gasto de "Ayuntamiento · 2026/14": 10,00 € → 8,00 €']);
    }

    public function test_the_shares_of_a_justified_grant_are_kept_and_say_why_they_do_not_change(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $entry = $this->anEntry(grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->assertSee('(cerrada)')
            ->fillForm(['notes' => 'Con nota'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'notes' => 'Con nota']);
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->fillForm(['grants' => []])
            ->assertSee('Imputar a una subvención')
            ->call('save')
            ->assertNotified(EntryActions::refusal(EntryRefusal::GrantUnavailable));
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->fillForm(['kind' => 'transfer', 'to_account_id' => $this->anAccount('Caja de las jornadas')->id])
            ->call('save')
            ->assertNotified(EntryActions::refusal(EntryRefusal::GrantUnavailable));
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'kind' => 'expense']);
        Livewire::test(ListTreasuryEntries::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($this->model($entry)), ['confirmation' => true])
            ->assertNotified(EntryActions::refusal(EntryRefusal::GrantUnavailable));
        $this->assertDatabaseCount('treasury_grant_shares', 1);
    }

    public function test_another_kind_and_back_keeps_what_is_shared(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $entry = $this->anEntry(grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);
        $dropped = 'Al guardar se quitará lo que tenía imputado.';

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->set('data.kind', 'transfer')
            ->assertSee($dropped)
            ->set('data.kind', 'expense')
            ->assertDontSee($dropped)
            ->assertSet('data.grants.0.amount', '10,00')
            ->fillForm(['category_id' => $this->usual('Alquiler del local')])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_grant_shares', ['entry_id' => $entry->id, 'kind' => 'spent', 'amount_cents' => 1_000]);

        // What came in of a grant becomes what was spent of it
        $page = Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'income', 'amount' => '50', 'category_id' => $this->usual('Subvenciones de la actividad'), 'concept' => 'Pago'])
            ->set('data.grants', [['grant_id' => $grant->id, 'kind' => 'received', 'amount' => '50']])
            ->set('data.kind', 'expense')
            ->assertSet('data.grants.0.kind', 'spent');

        $page->set('data.kind', 'transfer')->fillForm(['to_account_id' => $this->anAccount('Caja de las jornadas')->id])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseCount('treasury_grant_shares', 1);
    }

    public function test_what_it_is_for_a_grant_follows_the_category_unless_chosen_by_hand(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $closed = $this->aGrant($grant->activityId, GrantStatus::Closed, '2025/1');
        [$rent, $repayments] = [$this->usual('Alquiler del local'), $this->usual('Reintegro de subvenciones')];

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['amount' => '50', 'concept' => 'Devolución'])
            ->set('data.grants', [['grant_id' => null, 'kind' => 'spent', 'amount' => null], ['grant_id' => $closed->id, 'kind' => 'spent', 'amount' => '1']])
            ->set('data.grants.0.grant_id', $grant->id)
            ->set('data.category_id', $repayments)
            ->assertSet('data.grants.0.kind', 'repaid')
            // Its status takes nothing: it is left as it was
            ->assertSet('data.grants.1.kind', 'spent')
            ->set('data.category_id', $rent)
            ->assertSet('data.grants.0.kind', 'spent')
            ->set('data.grants.0.kind', 'repaid')
            ->set('data.category_id', $this->usual('Publicidad e imprenta'))
            ->assertSet('data.grants.0.kind', 'repaid');
    }

    public function test_one_shared_with_its_deletion_open_is_not_deleted(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $entry = $this->anEntry();

        foreach ([fn () => Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(DeleteAction::class),
            fn () => Livewire::test(ListTreasuryEntries::class)->mountAction(TestAction::make(DeleteAction::class)->table($this->model($entry)))] as $cents => $open) {
            $page = $open();
            $this->editEntry($entry->id, $this->entryData(grants: [$this->share($grant, GrantShareKind::Spent, 500 + $cents)]));
            $page->fillForm(['confirmation' => true])->callMountedAction()
                ->assertNotified('Alguien ha cambiado la entrada mientras tenías el diálogo abierto y no se ha borrado. Ciérralo y vuelve a abrirlo para ver cómo está.');
        }

        $this->assertDatabaseHas('treasury_grant_shares', ['entry_id' => $entry->id]);
    }

    public function test_deleting_one_says_which_grants_it_leaves(): void
    {
        $this->firstYear();
        $entry = $this->anEntry(grants: [$this->share($this->aGrant(), GrantShareKind::Spent, 600)]);

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(DeleteAction::class)
            ->assertMountedActionModalSee('dejará de contar en Ayuntamiento · 2026/14: 6,00 € (gasto)')
            ->fillForm(['confirmation' => true])
            ->callMountedAction();
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_the_ledger_is_filtered_by_grant_and_by_what_is_of_none(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $category = $this->usual('Subvenciones de la actividad');
        $spent = $this->model($this->anEntry(cents: 10_000, grants: [$this->share($grant, GrantShareKind::Spent, 6_000)]));
        $received = $this->model($this->anEntry(EntryKind::Income, 20_000, categoryId: $category, grants: [$this->share($grant, GrantShareKind::Received, 20_000)]));
        $unshared = $this->model($this->anEntry(EntryKind::Income, 500, categoryId: $category));
        $rent = $this->model($this->anEntry());

        Livewire::test(ListTreasuryEntries::class)
            ->assertDontSee('De esta subvención')
            ->filterTable('grant', $grant->id)
            ->assertCanSeeTableRecords([$spent, $received])
            ->assertCanNotSeeTableRecords([$unshared, $rent])
            ->assertSee('De esta subvención: cobrado 200,00 € · aplicado 60,00 € · reintegrado 0,00 €.')
            ->removeTableFilter('grant')
            ->filterTable('notice', 'grant_unshared')
            ->assertCanSeeTableRecords([$unshared])
            ->assertCanNotSeeTableRecords([$spent, $received, $rent]);
    }

    public function test_the_dialog_of_a_row_stays_when_a_change_takes_it_out_of_the_grant(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $entry = $this->model($this->anEntry(grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]));
        $page = Livewire::test(ListTreasuryEntries::class)->filterTable('grant', $grant->id)->mountAction(TestAction::make(EntryActions::VOUCHERS)->table($entry));

        $this->editEntry($entry->id, $this->entryData());

        $page->fillForm(['vouchers' => []])->assertActionMounted(TestAction::make(EntryActions::VOUCHERS)->table($entry));
    }

    public function test_a_reversal_proposes_what_it_undoes_of_each_grant(): void
    {
        [$grant, $entry] = $this->anApprovedShare();

        $page = Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(EntryActions::REVERSE)
            ->assertMountedActionModalSee(['Qué se deshace de cada subvención', 'Ayuntamiento · 2026/14'])
            ->assertSet('mountedActions.0.data.grants.0.amount', '60,00')
            ->set('mountedActions.0.data.amount', '50')
            ->assertSet('mountedActions.0.data.grants.0.amount', '30,00');

        $page->set('mountedActions.0.data.grants.0.amount', '5')
            ->fillForm(['notes' => 'De más'])
            ->callMountedAction()
            ->assertNotified(EntryActions::refusal(EntryRefusal::UndoneShares));
        $this->assertDatabaseCount('treasury_entries', 1);

        $page->set('mountedActions.0.data.grants.0.amount', '10')->callMountedAction()->assertNotified('Contraasiento apuntado');
        $this->assertDatabaseHas('treasury_grant_shares', ['grant_id' => $grant->id, 'counted_cents' => -1_000]);

        // Changed afterwards from its page
        $reversal = TreasuryEntryModel::query()->whereNotNull('reverses_entry_id')->sole();
        Livewire::test(EditTreasuryEntry::class, ['record' => $reversal->id])
            ->fillForm(['grants' => [['grant_id' => $grant->id, 'kind' => 'spent', 'amount' => '20']]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_grant_shares', ['entry_id' => $reversal->id, 'counted_cents' => -2_000]);
    }

    public function test_a_reversal_of_what_was_of_no_grant_undoes_nothing_of_it(): void
    {
        [, $entry] = $this->anApprovedShare();

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(EntryActions::REVERSE)
            ->set('mountedActions.0.data.amount', '40')
            ->set('mountedActions.0.data.grants.0.amount', '0')
            ->fillForm(['notes' => 'De más'])
            ->callMountedAction()
            ->assertNotified('Contraasiento apuntado');
        $this->assertDatabaseCount('treasury_grant_shares', 1);
    }

    /**
     * An expense of 100 € of an approved year, 60 € of it of a grant
     *
     * @return array{Grant, Entry}
     */
    private function anApprovedShare(): array
    {
        $year = $this->firstYear('2025-01-01');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $grant = $this->aGrant();
        $entry = $this->anEntry(cents: 10_000, on: '2025-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 6_000)]);
        $this->approved($year);

        return [$grant, $entry];
    }

    private function model(Entry $entry): TreasuryEntryModel
    {
        return TreasuryEntryModel::query()->findOrFail($entry->id);
    }
}
