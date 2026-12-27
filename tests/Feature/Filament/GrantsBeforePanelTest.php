<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use DateTimeImmutable;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewFiscalYear;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\CreateTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\CreateTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\EditTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ListTreasuryGrants;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\PrintGrantAccount;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ViewTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\ViewTreasuryPending;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\GrantAccountActions;
use Modules\Treasury\Filament\Support\PendingActions;
use Modules\Treasury\Filament\Support\VoucherArchiveAction;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsExports;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Antes de empezar a usar la tesorería»: the grants already under way when the first year started
 */
final class GrantsBeforePanelTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsExports;

    private const string SECTION = 'Antes de empezar a usar la tesorería';

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private string $owed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([FiscalYearResource::class, TreasuryAccountResource::class, TreasuryBudgetResource::class, TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class, TreasuryStatementLineResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY));
        $this->firstYear(opening: $this->opening([$this->anAccount()->id => 100_000], [], [
            $this->pending(PendingDirection::Receivable, 'Segundo pago de 2025', 30_000),
            $this->pending(PendingDirection::Payable, 'Factura vieja', 5_000),
        ]));
        $this->owed = TreasuryPendingModel::query()->where('concept', 'Segundo pago de 2025')->sole()->id;
    }

    public function test_it_is_asked_only_of_one_granted_before_the_first_year(): void
    {
        $page = Livewire::test(CreateTreasuryGrant::class)
            ->fillForm(['granter' => 'Ayuntamiento', 'reference' => '2025/3', 'activity_id' => $this->anActivity()->id])
            ->assertDontSee(self::SECTION)
            ->fillForm(['status' => 'granted', 'granted' => '1.000', 'granted_on' => '2026-01-01'])
            ->assertDontSee(self::SECTION)
            ->fillForm(['granted_on' => '2025-12-31'])
            ->assertSee([self::SECTION, 'Lo que llegó antes del 01/01/2026.', 'Si devolvisteis algo, réstalo.', 'Lo que ya se había gastado de ella antes de esa fecha.'])
            ->assertFormFieldExists('opening_pendings', fn (Select $field): bool => $field->getOptions() === [$this->owed => 'Segundo pago de 2025 · 300,00 €']);
        $page->fillForm(['received_before' => '700', 'spent_before' => '400,50', 'opening_pendings' => [$this->owed]])->call('create')->assertHasNoFormErrors();

        $grant = TreasuryGrantModel::query()->sole();
        $this->assertSame([70_000, 40_050], [$grant->received_before_cents, $grant->spent_before_cents]);
        $this->assertDatabaseHas('treasury_pendings', ['id' => $this->owed, 'grant_id' => $grant->id]);

        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])
            ->assertFormSet(['received_before' => '700,00', 'spent_before' => '400,50', 'opening_pendings' => [$this->owed]])
            ->fillForm(['spent_before' => null, 'opening_pendings' => []])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([70_000, null, null], [$grant->refresh()->received_before_cents, $grant->spent_before_cents, TreasuryPendingModel::query()->findOrFail($this->owed)->grant_id]);
    }

    public function test_giving_back_what_the_opening_had_to_be_paid_settles_it(): void
    {
        $grant = $this->aGrantWithMoneyLeft();
        $left = TreasuryPendingModel::query()->where('concept', 'Factura vieja')->sole()->id;
        $row = static fn (string $amount, string $kind = 'repaid'): array => ['grants' => ['a' => ['grant_id' => $grant->id, 'kind' => $kind, 'amount' => $amount]]];
        $reminder = 'Si en la apertura dejaste este dinero como pendiente de pago, elígelo';

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'expense', 'occurred_on' => '2026-02-01', 'amount' => '32', 'category_id' => $this->usual('Reintegro de subvenciones'), 'concept' => 'Devolución', ...$row('30', 'spent')])
            ->assertDontSee($reminder)
            ->fillForm($row('30'))
            ->assertSee($reminder)
            ->fillForm(['settles_pending_id' => $left])
            ->assertDontSee($reminder)
            ->assertSee(['Salda 30,00 € y quedan 20,00 €. Los otros 2,00 € de esta entrada no saldan el pendiente.', 'Con esto queda saldado'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotNotified('Esta entrada salda 30,00 €, y no 32,00 €');

        $entry = TreasuryEntryModel::query()->sole();
        $this->assertSame([-3_000, 2_000], [$entry->settled_cents, $this->leftOf($left)]);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->assertSee('Factura vieja · salda 30,00 €')
            ->assertDontSee('cuenta en el ejercicio');
    }

    public function test_what_is_not_left_of_the_grant_is_told_before_saving(): void
    {
        $left = TreasuryPendingModel::query()->where('concept', 'Factura vieja')->sole()->id;
        $form = fn (Grant $grant): array => ['kind' => 'expense', 'occurred_on' => '2026-02-01', 'amount' => '45', 'category_id' => $this->usual('Reintegro de subvenciones'), 'concept' => 'Devolución', 'settles_pending_id' => $left, 'grants' => ['a' => ['grant_id' => $grant->id, 'kind' => 'repaid', 'amount' => '45']]];
        $refusal = 'A esta subvención ya no le queda nada en ese pendiente.';

        // 40 € of the 50 € that are pending are of the first one, and nothing of the other
        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm($form($this->aGrantWithMoneyLeft(4_000)))
            ->assertSee('Salda 40,00 € y quedan 10,00 €. Los otros 5,00 € de esta entrada no saldan el pendiente.')
            ->fillForm($form($this->aGrant()))
            ->assertSee($refusal)
            ->call('create')
            ->assertNotified($refusal.' Quítalo de la entrada, o revisa en su ficha lo cobrado y lo gastado antes.')
            // Nor is anybody told to choose it then
            ->fillForm(['settles_pending_id' => null])
            ->assertDontSee('Si en la apertura dejaste este dinero como pendiente de pago');
        $this->assertSame(0, TreasuryEntryModel::query()->count());
    }

    public function test_an_entry_settled_whole_stays_so_when_it_is_opened_again(): void
    {
        $left = TreasuryPendingModel::query()->where('concept', 'Factura vieja')->sole()->id;
        $entry = $this->anEntry(cents: 5_000, on: '2026-02-01', categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($this->aGrantWithMoneyLeft(4_000), GrantShareKind::Repaid, 5_000)], settles: $left, whole: true);
        $this->assertSame(0, $this->leftOf($left));

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->assertFormSet(['settles_whole' => true])->fillForm(['concept' => 'Otro'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(0, $this->leftOf($left));
    }

    /**
     * Less is of the grant than when it was given back, and what is left there is of something else: saving
     * another concept does not take it
     */
    public function test_saving_it_again_never_settles_what_is_of_something_else(): void
    {
        $left = TreasuryPendingModel::query()->where('concept', 'Factura vieja')->sole()->id;
        $grant = $this->aGrantWithMoneyLeft(4_000);
        $entry = $this->anEntry(cents: 3_000, on: '2026-02-01', categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($grant, GrantShareKind::Repaid, 3_000)], settles: $left);
        $this->anEntry(cents: 1_500, on: '2026-02-02', grants: [$this->share($grant, GrantShareKind::Spent, 1_500)], settles: $left);
        $this->assertSame(500, $this->leftOf($left));

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->assertFormSet(['settles_whole' => false])
            ->assertSee('Salda 25,00 € y quedan 10,00 €.')
            ->fillForm(['concept' => 'Otro'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(1_000, $this->leftOf($left));
    }

    public function test_when_several_are_linked_the_one_that_settles_nothing_is_said(): void
    {
        $grant = $this->aGrantWithMoneyLeft(4_000);
        $left = TreasuryPendingModel::query()->where('concept', 'Factura vieja')->sole()->id;
        $entries = array_map(fn (int $cents, string $concept): string => $this->anEntry(cents: $cents, on: '2026-02-01', concept: $concept, grants: [$this->share($grant, GrantShareKind::Repaid, $cents)])->id, [4_000, 500], ['Primera', 'Segunda']);

        Livewire::test(ViewTreasuryPending::class, ['record' => $left])
            ->mountAction(PendingActions::SETTLE)
            ->fillForm(['entries' => $entries])
            ->callMountedAction()
            ->assertNotified('A la subvención de la entrada "01/02/2026 · Segunda · 5,00 €" ya no le queda nada en este pendiente. Quita esa entrada de la selección. No se ha vinculado ninguna.');

        $this->assertSame(5_000, $this->leftOf($left));
    }

    public function test_choosing_what_is_pending_without_saying_which_grant_is_given_back_is_told(): void
    {
        $this->aGrant();
        $left = TreasuryPendingModel::query()->where('concept', 'Factura vieja')->sole()->id;
        $unsaid = 'Si estás devolviendo una subvención, impútala abajo como Reintegro.';

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'expense', 'occurred_on' => '2026-02-01', 'amount' => '30', 'category_id' => $this->usual('Alquiler del local'), 'concept' => 'Devolución', 'settles_pending_id' => $left])
            ->assertDontSee($unsaid)
            ->fillForm(['category_id' => $this->usual('Reintegro de subvenciones')])
            ->assertSee($unsaid)
            ->fillForm(['grants' => ['a' => ['grant_id' => $this->aGrantWithMoneyLeft()->id, 'kind' => 'repaid', 'amount' => '30']]])
            ->assertDontSee($unsaid)
            ->fillForm(['grants' => []])
            // It does not stop anybody
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame(1, TreasuryEntryModel::query()->count());
    }

    public function test_several_grants_are_not_given_back_in_an_entry_that_settles_it(): void
    {
        $left = TreasuryPendingModel::query()->where('concept', 'Factura vieja')->sole()->id;
        $row = fn (): array => ['grant_id' => $this->aGrant()->id, 'kind' => 'repaid', 'amount' => '10'];

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'expense', 'occurred_on' => '2026-02-01', 'amount' => '20', 'category_id' => $this->usual('Reintegro de subvenciones'), 'concept' => 'Devolución', 'settles_pending_id' => $left, 'grants' => ['a' => $row(), 'b' => $row()]])
            ->call('create')
            ->assertNotified('Un reintegro que salda un pendiente solo puede ser de una subvención. Apunta una entrada por cada una.');

        $this->assertSame(0, TreasuryEntryModel::query()->count());
    }

    public function test_what_was_given_back_can_be_linked_from_what_the_opening_had_to_be_paid(): void
    {
        [$one, $other] = [$this->aGrantWithMoneyLeft(), $this->aGrant()];
        $left = TreasuryPendingModel::query()->where('concept', 'Factura vieja')->sole()->id;
        $entry = $this->anEntry(cents: 3_000, on: '2026-02-01', concept: 'De una', grants: [$this->share($one, GrantShareKind::Repaid, 3_000)]);
        $this->anEntry(cents: 3_000, on: '2026-02-01', concept: 'De dos', grants: [$this->share($one, GrantShareKind::Repaid, 1_000), $this->share($other, GrantShareKind::Repaid, 1_000)]);

        Livewire::test(ViewTreasuryPending::class, ['record' => $left])
            ->mountAction(PendingActions::SETTLE)
            ->assertMountedActionModalSee('De una')
            ->assertMountedActionModalDontSee('De dos')
            ->fillForm(['entries' => [$entry->id]])
            ->callMountedAction()
            ->assertNotified('1 entrada vinculada.');

        $this->assertSame(2_000, $this->leftOf($left));
    }

    public function test_what_is_typed_and_then_hidden_is_not_kept(): void
    {
        Livewire::test(CreateTreasuryGrant::class)
            ->fillForm(['granter' => 'Ayuntamiento', 'reference' => '2025/3', 'activity_id' => $this->anActivity()->id, 'status' => 'granted', 'granted' => '1.000', 'granted_on' => '2025-12-31'])
            ->fillForm(['received_before' => '700'])
            ->fillForm(['granted_on' => '2026-02-01'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(TreasuryGrantModel::query()->sole()->received_before_cents);
    }

    public function test_what_does_not_go_with_it_is_said_beside_its_field(): void
    {
        $grant = $this->under(new GrantBefore(Money::fromCents(70_000), pendingIds: [$this->owed]));
        $page = Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id]);

        $page->fillForm(['status' => 'rejected'])->assertSee(self::SECTION)->call('save')->assertHasFormErrors(['status']);
        $page->fillForm(['status' => 'granted', 'granted_on' => '2026-02-01'])->assertSee(self::SECTION)->call('save')->assertHasFormErrors(['granted_on']);
        $page->fillForm(['granted_on' => '2025-10-01', 'received_before' => '0'])->call('save')->assertHasFormErrors(['received_before']);
        $this->assertSame([GrantStatus::Granted->value, 70_000], [TreasuryGrantModel::query()->sole()->status, TreasuryGrantModel::query()->sole()->received_before_cents]);

        // One of another grant is neither offered nor taken
        $other = $this->under(new GrantBefore);
        Livewire::test(EditTreasuryGrant::class, ['record' => $other->id])
            ->assertFormFieldHidden('opening_pendings')
            ->set('data.opening_pendings', [$this->owed])
            ->call('save');
        $this->assertDatabaseHas('treasury_pendings', ['id' => $this->owed, 'grant_id' => $grant->id]);
    }

    public function test_the_page_and_the_list_say_what_is_of_before(): void
    {
        $grant = $this->under(new GrantBefore(Money::fromCents(60_000), Money::fromCents(20_000), [$this->owed]));
        $plain = $this->aGrant();
        $view = fn () => Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id]);
        $view()->assertSee(['600,00 €', 'Incluye 600,00 € de antes del 01/01/2026', 'Incluye 200,00 € de antes del 01/01/2026', 'Segundo pago de 2025 · 300,00 €'])
            ->assertSeeInOrder(['En el libro', 'Cobrado antes del 01/01/2026', '600,00 €', 'Gastado antes del 01/01/2026', '200,00 €'])
            ->assertDontSee('Todavía no tiene cobros');
        $view()->assertActionHidden('delete');

        $this->collect();
        $view()->assertSeeInOrder(['Cobrado', '900,00 €', 'Remanente', '700,00 €'])->assertSeeInOrder(['Lo que faltaba', 'Salda un pendiente de la apertura', '300,00 €']);
        Livewire::test(ListTreasuryGrants::class)
            ->assertTableColumnStateSet('received', '900,00 €', $grant->id)
            ->assertTableColumnStateSet('left', '700,00 €', $grant->id)
            ->assertTableColumnStateSet('received', '0,00 €', $plain->id);
        Livewire::test(ViewTreasuryGrant::class, ['record' => $plain->id])->assertDontSee('Incluye')->assertSee('Todavía no tiene cobros');
    }

    public function test_the_ledger_finds_what_came_in_of_it(): void
    {
        $grant = $this->under(new GrantBefore(Money::fromCents(60_000), pendingIds: [$this->owed]));
        $this->collect();
        $this->anEntry(cents: 1_000, concept: 'Imprenta', grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);
        $this->anEntry(concept: 'De otra cosa');

        $page = Livewire::test(ListTreasuryEntries::class)
            ->filterTable('grant', $grant->id)
            ->assertCountTableRecords(2)
            // What was before is in no entry
            ->assertSee(['Lo que faltaba', 'cobrado 300,00 € · aplicado 10,00 €']);
        $summary = $this->workbook($this->export($page, 'xlsx'))['Resumen'];
        $this->assertContains(['Cobrado de esta subvención', 300], $summary);
    }

    public function test_its_account_says_what_is_to_be_added_by_hand(): void
    {
        $grant = $this->under(new GrantBefore(Money::fromCents(60_000), Money::fromCents(40_000), [$this->owed]));
        $this->collect();
        $this->anEntry(cents: 10_000, concept: 'Imprenta', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 10_000)]);
        $byHand = 'Gastado antes del 01/01/2026: 400,00 €. Añade a mano el detalle de esos gastos.';

        Livewire::test(PrintGrantAccount::class, ['record' => $grant->id])
            ->assertSeeInOrder(['Relación de gastos', 'Imprenta', 'Total', '100,00 €', '100,00 €', $byHand, 'Cobrado antes del 01/01/2026', '600,00 €', 'Lo que faltaba', '300,00 €', 'Remanente', '400,00 €']);
        $book = $this->workbook(base64_decode((string) data_get(Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->callAction(GrantAccountActions::XLSX)->__get('effects'), 'download.content')));
        $this->assertContains([$byHand], array_map(static fn (array $row): array => array_values(array_filter($row, filled(...))), $book['Gastos']));
        $this->assertStringContainsString('Cobrado antes del 01/01/2026', (string) json_encode($book['Cobros y reintegros'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // Without any expense in the ledger it is said as well
        $this->assertStringContainsString($byHand, Livewire::test(PrintGrantAccount::class, ['record' => $this->under(new GrantBefore(spent: Money::fromCents(40_000)))->id])->html());
    }

    /** With a voucher to download or without any */
    public function test_the_zip_of_vouchers_says_that_those_of_before_are_not_in_it(): void
    {
        $dialog = static fn (Grant $grant) => Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->mountAction(VoucherArchiveAction::NAME);

        $dialog($this->under(new GrantBefore(spent: Money::fromCents(50_000))))
            ->assertMountedActionModalSee('Los justificantes de lo gastado antes de empezar a usar la tesorería (500,00 €) no están en la web. Añádelos a mano.');
        $dialog($this->under(new GrantBefore(Money::fromCents(50_000))))->assertMountedActionModalDontSee('no están en la web');
    }

    public function test_its_history_and_every_refusal_have_their_text(): void
    {
        $grant = $this->under(new GrantBefore);
        $this->editGrant($grant->id, $this->data(new GrantBefore(Money::fromCents(60_000), Money::fromCents(40_000), [$this->owed]), $grant->activityId));

        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])
            ->mountAction(ChangeHistory::GRANT)
            ->assertMountedActionModalSee(['Cobrado antes: nada → 600,00 €', 'Gastado antes: nada → 400,00 €', 'Pendientes de la apertura: nada → Segundo pago de 2025']);

        foreach (['es', 'en'] as $locale) {
            foreach (OpeningRefusal::cases() as $refusal) {
                $this->assertTrue(app('translator')->hasForLocale('treasury::messages.opening.refusals.'.$refusal->value, $locale), $refusal->value);
            }
        }
    }

    public function test_collecting_what_was_pending_of_it_asks_nothing_else(): void
    {
        $grant = $this->under(new GrantBefore(pendingIds: [$this->owed]));

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'income', 'occurred_on' => '2026-03-01', 'category_id' => $this->usual('Subvenciones de la actividad'), 'activity_id' => $grant->activityId])
            ->set('data.settles_pending_id', $this->owed)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseCount('treasury_grant_shares', 0);
        Livewire::test(ListTreasuryGrants::class)->assertTableColumnStateSet('received', '300,00 €', $grant->id);
    }

    public function test_the_list_asks_the_same_however_many_there_are(): void
    {
        $queries = static function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListTreasuryGrants::class)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->under(new GrantBefore(Money::fromCents(60_000), pendingIds: [$this->owed]));
        $this->collect();
        $queries();
        $one = $queries();
        array_map(fn (int $cents): Grant => $this->under(new GrantBefore(Money::fromCents($cents))), [100, 200, 300]);

        $this->assertSame($one, $queries());
    }

    /** Also of one the closed accounts say nothing of, since nothing of it was in the ledger */
    public function test_what_is_said_of_before_with_a_closed_year_is_told_before_approving_it(): void
    {
        $grant = $this->under(new GrantBefore);
        $this->travelTo('2027-02-01 10:00:00');
        $year = app(FiscalYearRepositoryInterface::class)->first() ?? $this->fail('There is one');
        $this->closed($year);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY, TreasuryPermissions::CLOSE));
        $page = fn () => Livewire::test(ViewClosing::class, ['record' => $year->id])->assertOk();
        $page()->assertDontSee('Alguna subvención ha cambiado');

        $this->editGrant($grant->id, $this->data(new GrantBefore(Money::fromCents(60_000)), $grant->activityId));
        $page()->assertSee('Alguna subvención ha cambiado');
    }

    /** The opening had it to be collected, and so has the grant: told twice until somebody says it is the same */
    public function test_what_may_be_to_be_collected_twice_is_told_in_the_closing(): void
    {
        $year = app(FiscalYearRepositoryInterface::class)->first();
        $page = fn () => Livewire::test(ViewClosing::class, ['record' => $year?->id])->assertOk();
        $title = 'Puede que un cobro cuente dos veces';
        $this->under(new GrantBefore(Money::fromCents(30_000), Money::fromCents(30_000)));
        $page()->assertDontSee($title);

        $grant = $this->under(new GrantBefore(Money::fromCents(20_000), Money::fromCents(50_000)));
        $page()->assertSee([$title, 'De Ayuntamiento · 2026/14 se gastó antes de abrir la tesorería más de lo que había llegado, y la apertura tiene cobros pendientes sin subvención: Segundo pago de 2025.']);

        $this->editGrant($grant->id, $this->data(new GrantBefore(Money::fromCents(20_000), Money::fromCents(50_000), [$this->owed]), $grant->activityId));
        $page()->assertDontSee($title);
    }

    public function test_what_was_given_up_is_not_told_to_count_twice(): void
    {
        $year = app(FiscalYearRepositoryInterface::class)->first() ?? $this->fail('There is one');
        $this->under(new GrantBefore(spent: Money::fromCents(50_000)));
        $this->writeOff($this->owed, $year);

        Livewire::test(ViewClosing::class, ['record' => $year->id])->assertDontSee('Puede que un cobro cuente dos veces');
    }

    /** Spent before, and nothing else changed: it moves what is owed all the same */
    public function test_what_is_said_to_be_spent_before_is_told_too(): void
    {
        $grant = $this->under(new GrantBefore(Money::fromCents(60_000)));
        $this->travelTo('2027-02-01 10:00:00');
        $closed = $this->closed(app(FiscalYearRepositoryInterface::class)->first() ?? $this->fail('There is one'));
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY, TreasuryPermissions::CLOSE));
        $page = fn () => Livewire::test(ViewClosing::class, ['record' => $closed->id]);
        $page()->assertDontSee('Alguna subvención ha cambiado desde que se cerró');

        $this->editGrant($grant->id, $this->data(new GrantBefore(Money::fromCents(60_000), Money::fromCents(60_000)), $grant->activityId));
        $page()->assertSee('Alguna subvención ha cambiado desde que se cerró');
    }

    public function test_deleting_the_first_year_says_what_the_grants_lose_with_it(): void
    {
        $year = app(FiscalYearRepositoryInterface::class)->first();
        $delete = fn () => Livewire::test(ViewFiscalYear::class, ['record' => $year?->id])->mountAction('delete');
        $delete()->assertMountedActionModalDontSee('de antes de empezar a usar la tesorería');

        $this->under(new GrantBefore(Money::fromCents(60_000)));
        $delete()->assertMountedActionModalSee('En 1 subvención se borrará también lo de antes de empezar a usar la tesorería');
        $this->under(new GrantBefore(pendingIds: [$this->owed]));
        $delete()->assertMountedActionModalSee('En 2 subvenciones se borrará también lo de antes de empezar a usar la tesorería')
            ->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame([], app(GrantRepositoryInterface::class)->withBefore());
    }

    private function under(GrantBefore $before): Grant
    {
        return app(GrantServiceInterface::class)->create($this->data($before, $this->anActivity('Jornadas '.uniqid())->id), null);
    }

    private function data(GrantBefore $before, string $activityId): GrantDataDTO
    {
        return $this->grantData($activityId, data: ['grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => $before]);
    }

    private function collect(): void
    {
        $this->anEntry(EntryKind::Income, 30_000, categoryId: $this->usual('Subvenciones de la actividad'), concept: 'Lo que faltaba', settles: $this->owed);
    }

    /**
     * One with that much come in and not spent when the first year opened
     */
    private function aGrantWithMoneyLeft(int $cents = 40_000): Grant
    {
        return app(GrantServiceInterface::class)->create($this->grantData($this->anActivity('Jornadas de '.$cents)->id, data: [
            'reference' => '2025/'.$cents, 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents(100_000 - $cents)),
        ]), null);
    }
}
