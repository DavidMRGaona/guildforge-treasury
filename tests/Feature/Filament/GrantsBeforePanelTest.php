<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use DateTimeImmutable;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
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
            ->assertFormFieldExists('opening_pendings', fn (Select $field): bool => $field->getOptions() === [$this->owed => 'Segundo pago de 2025 · 300,00 €'])
            ->assertFormFieldExists('opening_to_pay', fn (Select $field): bool => $field->getOptions() === [$this->pendingCalled('Factura vieja') => 'Factura vieja · 50,00 €']);
        $page->fillForm(['received_before' => '700', 'spent_before' => '400,50', 'opening_pendings' => [$this->owed], 'opening_to_pay' => [$this->pendingCalled('Factura vieja')]])->call('create')->assertHasNoFormErrors();

        $grant = TreasuryGrantModel::query()->sole();
        $this->assertSame([70_000, 40_050], [$grant->received_before_cents, $grant->spent_before_cents]);
        $this->assertDatabaseHas('treasury_pendings', ['id' => $this->owed, 'grant_id' => $grant->id]);
        $this->assertDatabaseHas('treasury_pendings', ['concept' => 'Factura vieja', 'grant_id' => $grant->id]);

        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])
            ->assertFormSet(['received_before' => '700,00', 'spent_before' => '400,50', 'opening_pendings' => [$this->owed], 'opening_to_pay' => [$this->pendingCalled('Factura vieja')]])
            ->fillForm(['spent_before' => null, 'opening_pendings' => [], 'opening_to_pay' => []])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([70_000, null, null], [$grant->refresh()->received_before_cents, $grant->spent_before_cents, TreasuryPendingModel::query()->findOrFail($this->owed)->grant_id]);
    }

    public function test_what_does_not_go_with_what_was_left_is_said_beside_its_field(): void
    {
        $left = $this->pendingCalled('Factura vieja');
        $form = static fn (string $came): array => ['granter' => 'Ayuntamiento', 'reference' => '2025/3', 'status' => 'granted', 'granted' => '1.000', 'granted_on' => '2025-12-31', 'received_before' => $came, 'spent_before' => '600', 'opening_to_pay' => [$left]];

        Livewire::test(CreateTreasuryGrant::class)
            ->fillForm(['activity_id' => $this->anActivity()->id, ...$form('640')])
            ->call('create')
            ->assertHasFormErrors(['opening_to_pay'])
            ->assertSee('El pendiente de pago es mayor que lo que quedaba sin gastar.')
            ->fillForm($form('650'))
            ->call('create')
            ->assertHasNoFormErrors();

        $grant = app(GrantRepositoryInterface::class)->find((string) TreasuryGrantModel::query()->sole()->id) ?? $this->fail('It is there');
        $this->anEntry(cents: 1_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 1_000)], settles: $left);
        Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])
            ->fillForm(['opening_to_pay' => []])
            ->call('save')
            ->assertHasFormErrors(['opening_to_pay'])
            ->assertSee('Ese pendiente ya lo saldan algunas entradas o está dado de baja. Quítalo antes de las entradas, o deshaz la baja.');
    }

    public function test_giving_back_what_was_left_of_a_grant_settles_it(): void
    {
        $grant = $this->aGrantWithMoneyLeft(5_000);
        $left = $this->pendingCalled('Factura vieja');
        $row = static fn (string $amount, string $kind = 'repaid'): array => ['grants' => ['a' => ['grant_id' => $grant->id, 'kind' => $kind, 'amount' => $amount]]];
        $reminder = 'En la apertura dejaste dinero de esta subvención como pendiente de pago.';

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'expense', 'occurred_on' => '2026-02-01', 'amount' => '32', 'category_id' => $this->usual('Reintegro de subvenciones'), 'concept' => 'Devolución'])
            ->assertDontSee($reminder)
            // Spent or given back, it was what was left
            ->fillForm($row('30', 'spent'))
            ->assertSee($reminder)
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

        // With nothing left there, nobody is told
        $this->anEntry(cents: 2_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 2_000)], settles: $left);
        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'expense', 'occurred_on' => '2026-02-01', 'amount' => '32', ...$row('30')])
            ->assertDontSee($reminder);
    }

    /** Nobody said it in the page of the grant, and what is pending there may be anything else */
    public function test_what_was_left_is_asked_to_be_said_in_the_page_of_the_grant(): void
    {
        $form = static fn (Grant $grant): array => ['kind' => 'expense', 'occurred_on' => '2026-02-01', 'amount' => '30', 'grants' => ['a' => ['grant_id' => $grant->id, 'kind' => 'repaid', 'amount' => '30']]];
        $asked = 'Si en la apertura dejaste como pendiente de pago lo que sobraba de esta subvención, elígelo antes en su ficha.';

        $page = Livewire::test(CreateTreasuryEntry::class)
            ->fillForm($form($this->aGrantWithMoneyLeft(4_000, isSaid: false)))
            ->assertSee($asked)
            // It does not ask for anything of one that had nothing left
            ->fillForm($form($this->aGrant()))
            ->assertDontSee($asked);

        $page->fillForm([...$form($this->aGrantWithMoneyLeft(5_000, isSaid: false)), 'concept' => 'Devolución', 'category_id' => $this->usual('Reintegro de subvenciones'), 'settles_pending_id' => $this->pendingCalled('Factura vieja')])
            // Choosing what is pending does not say how much of it is of the grant, and here it cannot be saved
            ->assertSee([$asked, 'Un reintegro solo salda lo que sobraba de su subvención.'])
            ->assertDontSee('Salda 30,00 €')
            ->call('create')
            ->assertNotified('Un reintegro solo salda lo que sobraba de su subvención. Si lo dejaste en la apertura, elígelo antes en la ficha de la subvención.');
        $this->assertSame(0, TreasuryEntryModel::query()->count());

        // Spent it can be, whatever part of it is of the grant, so it is asked all the same
        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm([...$form($this->aGrantWithMoneyLeft(3_000, isSaid: false)), 'settles_pending_id' => $this->pendingCalled('Factura vieja'), 'grants' => ['a' => ['grant_id' => TreasuryGrantModel::query()->where('reference', '2025/3000')->sole()->id, 'kind' => 'spent', 'amount' => '30']]])
            ->assertSee([$asked, 'Salda 30,00 € y quedan 20,00 €.']);
    }

    /**
     * 50 € are pending and 30 € were left of the grant. With the first year closed it can be opened again, and
     * once it is approved nobody can split them
     */
    public function test_what_to_do_is_another_thing_once_the_opening_cannot_be_corrected(): void
    {
        $year = app(FiscalYearRepositoryInterface::class)->first() ?? $this->fail('There is one');
        $grant = $this->aGrantWithMoneyLeft(3_000, isSaid: false);
        $left = $this->pendingCalled('Factura vieja');
        $says = fn (string $what) => Livewire::test(EditTreasuryGrant::class, ['record' => $grant->id])->fillForm(['opening_to_pay' => [$left]])->call('save')->assertHasFormErrors(['opening_to_pay'])->assertSee($what);
        $entry = fn (string $kind) => Livewire::test(CreateTreasuryEntry::class)->fillForm(['kind' => 'expense', 'occurred_on' => '2027-02-01', 'amount' => '30', 'concept' => 'Una entrada', 'category_id' => $this->usual('Reintegro de subvenciones'), 'settles_pending_id' => $left, 'grants' => ['a' => ['grant_id' => $grant->id, 'kind' => $kind, 'amount' => '30']]]);
        $says('Si incluye algo más, sepáralo en la apertura.');

        $this->travelTo('2027-06-15 10:00:00');
        $this->closed($year);
        $says('Si incluye algo más, reabre el primer ejercicio y sepáralo en la apertura.');

        $this->approveYear($year->id);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $says('Si incluye algo más, ya no se puede separar, así que no lo elijas aquí.');
        $tooLate = 'Puede que lo que sobraba de esta subvención (30,00 €) esté en un pendiente de la apertura con algo más, y ya no se puede separar.';
        $entry('spent')->assertSee([$tooLate, 'Salda 30,00 € y quedan 20,00 €.'])->assertDontSee('elígelo antes en su ficha');
        $refused = 'Un reintegro solo salda lo que sobraba de su subvención, y hay que elegirlo antes en su ficha. Si la ficha no lo admite porque lleva algo más, quita la imputación de esta entrada: saldará el pendiente igual. La ficha lo seguirá contando como remanente.';
        $entry('repaid')->assertSee([$tooLate, $refused])->call('create')->assertNotified($refused)
            // As it says
            ->set('data.grants', [])
            ->assertDontSee($tooLate)
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame(2_000, $this->leftOf($left));
    }

    /** While the opening can be corrected: afterwards nobody can split what has something else in it */
    public function test_that_nobody_said_whose_what_is_to_be_paid_is_is_told_in_the_closing_of_the_first_year(): void
    {
        $year = app(FiscalYearRepositoryInterface::class)->first() ?? $this->fail('There is one');
        $page = fn (string $id) => Livewire::test(ViewClosing::class, ['record' => $id])->assertOk();
        $title = 'Puede que falte decir de quién es un pendiente de pago';
        $this->aGrant();
        $this->under(new GrantBefore(Money::fromCents(60_000), Money::fromCents(60_000)));
        $page($year->id)->assertDontSee($title);

        $this->aGrantWithMoneyLeft(5_000, isSaid: false);
        $page($year->id)->assertSee([$title, 'De Ayuntamiento · 2025/5000 quedaba dinero sin gastar al abrir la tesorería, y la apertura tiene pagos pendientes sin subvención: Factura vieja.']);

        // Paid already, it may have been that money all the same
        $this->anEntry(cents: 5_000, on: '2026-02-01', settles: $this->pendingCalled('Factura vieja'));
        $page($year->id)->assertSee($title);
        $this->travelTo('2027-06-15 10:00:00');
        $this->approved($year);
        $page(app(FiscalYearServiceInterface::class)->openNext(null)->id)->assertDontSee($title);
    }

    public function test_what_was_left_already_said_is_not_told_in_the_closing(): void
    {
        $this->aGrantWithMoneyLeft(5_000);

        Livewire::test(ViewClosing::class, ['record' => app(FiscalYearRepositoryInterface::class)->first()?->id])->assertDontSee('Puede que falte decir de quién es un pendiente de pago');
    }

    public function test_what_is_not_of_the_grant_is_told_before_saving(): void
    {
        $grant = $this->aGrantWithMoneyLeft(5_000);
        $left = $this->pendingCalled('Factura vieja');
        $refusal = 'Ese pendiente es dinero que sobraba de una subvención. Imputa a ella lo que has gastado o devuelto, o elige otro.';

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'expense', 'occurred_on' => '2026-02-01', 'amount' => '60', 'category_id' => $this->usual('Alquiler del local'), 'concept' => 'Alquiler', 'settles_pending_id' => $left])
            // Its grant was proposed, and somebody takes it out
            ->assertDontSee($refusal)
            ->set('data.grants', [])
            ->assertSee($refusal)
            ->call('create')
            ->assertNotified($refusal)
            ->fillForm(['grants' => ['a' => ['grant_id' => $grant->id, 'kind' => 'spent', 'amount' => '55']]])
            ->assertSee('Salda 50,00 € y quedan 0,00 €. Los otros 10,00 € de esta entrada no saldan el pendiente.')
            ->assertDontSee($refusal)
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame(0, $this->leftOf($left));
    }

    /** Whoever chooses it finds the rest written: what it is of, and as what */
    public function test_choosing_what_was_left_proposes_its_grant(): void
    {
        $grant = $this->aGrantWithMoneyLeft(5_000);
        $left = $this->pendingCalled('Factura vieja');

        foreach ([['Alquiler del local', 'spent'], ['Reintegro de subvenciones', 'repaid']] as [$category, $kind]) {
            Livewire::test(CreateTreasuryEntry::class)
                ->fillForm(['kind' => 'expense', 'occurred_on' => '2026-02-01', 'category_id' => $this->usual($category)])
                ->set('data.settles_pending_id', $left)
                ->assertSet('data.amount', '50,00')
                ->tap(fn (Testable $page) => $this->assertSame([['grant_id' => $grant->id, 'kind' => $kind, 'amount' => '50,00']], array_values(array_map(static fn (array $row): array => ['grant_id' => $row['grant_id'], 'kind' => $row['kind'], 'amount' => $row['amount']], $page->get('data.grants')))));
        }
    }

    public function test_an_entry_settled_whole_stays_so_when_it_is_opened_again(): void
    {
        $grant = $this->aGrantWithMoneyLeft(5_000);
        $left = $this->pendingCalled('Factura vieja');
        $entry = $this->anEntry(cents: 4_500, on: '2026-02-01', categoryId: $this->usual('Reintegro de subvenciones'), grants: [$this->share($grant, GrantShareKind::Repaid, 4_000)], settles: $left, whole: true);
        $this->assertSame(0, $this->leftOf($left));

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->assertFormSet(['settles_whole' => true])->fillForm(['concept' => 'Otro'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, $this->leftOf($left));

        // And one that settled a part stays so with the rest in sight
        $this->editEntry($entry->id, $this->entryData(cents: 4_500, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Repaid, 4_000)], settles: $left));
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->assertFormSet(['settles_whole' => false])->fillForm(['concept' => 'Otro'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(1_000, $this->leftOf($left));
    }

    /** It settles all that was left, and that does not say that the rest of it is of the grant */
    public function test_what_is_of_no_grant_of_an_entry_that_settles_it_is_told_in_the_closing(): void
    {
        $grant = $this->aGrantWithMoneyLeft(5_000);
        $year = app(FiscalYearRepositoryInterface::class)->first();
        $this->anEntry(cents: 5_000, on: '2026-02-01', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 4_000)], settles: $this->pendingCalled('Factura vieja'), whole: true);

        Livewire::test(ViewClosing::class, ['record' => $year?->id])->assertSee('Un gasto de una actividad subvencionada sin imputar del todo');
    }

    /**
     * 50 € were left, and all of them are given back. 20 € are spent then without choosing what is pending, since
     * nothing is left there, and 20 € less are given back after all: those are pending again, and nobody is owed
     */
    public function test_the_entries_that_may_have_spent_what_is_still_pending_are_told_in_the_closing(): void
    {
        [$grant, $other] = [$this->aGrantWithMoneyLeft(5_000), $this->aGrant()];
        $left = $this->pendingCalled('Factura vieja');
        $year = app(FiscalYearRepositoryInterface::class)->first();
        $page = fn () => Livewire::test(ViewClosing::class, ['record' => $year?->id])->assertOk();
        $back = fn (int $cents) => $this->entryData(cents: $cents, on: '2026-02-01', categoryId: $this->usual('Reintegro de subvenciones'), concept: 'Devolución', grants: [$this->share($grant, GrantShareKind::Repaid, $cents)], settles: $left);
        $spent = fn (Grant $of, int $cents, string $concept, ?string $settles = null) => $this->anEntry(cents: $cents, on: '2026-02-02', concept: $concept, grants: [$this->share($of, GrantShareKind::Spent, $cents)], settles: $settles);
        $given = $this->anEntry(cents: 5_000, on: '2026-02-01', categoryId: $this->usual('Reintegro de subvenciones'), concept: 'Devolución', grants: [$this->share($grant, GrantShareKind::Repaid, 5_000)], settles: $left);
        $entry = $spent($grant, 2_000, 'Imprenta');
        $spent($other, 2_000, 'De otra');
        $title = 'Una entrada no salda del todo lo que sobraba de su subvención';
        $page()->assertDontSee($title);

        $this->editEntry($given->id, $back(3_000));
        $page()->assertSee([$title, 'Imprenta, del 02/02/2026 (20,00 €)'])
            ->assertSeeHtml('href="'.TreasuryEntryResource::getUrl('edit', ['record' => $entry->id]).'"')
            ->assertDontSee(['Devolución, del', 'De otra, del']);

        // Said that it was that money, nothing is pending
        $this->editEntry($entry->id, $this->entryData(cents: 2_000, on: '2026-02-02', concept: 'Imprenta', grants: [$this->share($grant, GrantShareKind::Spent, 2_000)], settles: $left));
        $this->assertSame(0, $this->leftOf($left));
        $page()->assertDontSee($title);

        // It settled 20 € of its 30 €, and may settle more now that less is given back
        $this->editEntry($entry->id, $this->entryData(cents: 3_000, on: '2026-02-02', concept: 'Imprenta', grants: [$this->share($grant, GrantShareKind::Spent, 3_000)], settles: $left));
        $this->editEntry($given->id, $back(2_500));
        $page()->assertSee([$title, 'Imprenta, del 02/02/2026 (30,00 €)']);

        // With many, how many more there are is said
        array_map(fn (int $number) => $spent($grant, 100, 'Gasto '.$number), range(1, 6));
        $page()->assertSee(['7 entradas no saldan del todo', 'Gasto 4, del', 'Y 2 más'])->assertDontSee('Gasto 5, del');
    }

    public function test_only_entries_of_the_grant_are_linked_from_what_was_left_of_it(): void
    {
        [$one, $other] = [$this->aGrantWithMoneyLeft(5_000), $this->aGrant()];
        $left = $this->pendingCalled('Factura vieja');
        $entry = $this->anEntry(cents: 3_500, on: '2026-02-01', concept: 'De las dos', grants: [$this->share($one, GrantShareKind::Repaid, 3_000), $this->share($other, GrantShareKind::Repaid, 500)]);
        $this->anEntry(cents: 3_000, on: '2026-02-01', concept: 'De la otra', grants: [$this->share($other, GrantShareKind::Spent, 1_000)]);
        $this->anEntry(cents: 3_000, on: '2026-02-01', concept: 'De nadie');

        Livewire::test(ViewTreasuryPending::class, ['record' => $left])
            ->mountAction(PendingActions::SETTLE)
            ->assertMountedActionModalSee('De las dos')
            ->assertMountedActionModalDontSee(['De la otra', 'De nadie'])
            ->fillForm(['entries' => [$entry->id]])
            ->callMountedAction()
            ->assertNotified('1 entrada vinculada.')
            // The rest is of the other one, and what it counts is said in the accounts
            ->assertSee('01/02/2026 · De las dos')
            ->assertDontSee('Diferencia que cuenta');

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
        $left = $this->aGrantWithMoneyLeft(5_000);
        Livewire::test(ViewTreasuryGrant::class, ['record' => $left->id])->assertSeeInOrder(['Pendientes de pago de la apertura', 'Factura vieja · 50,00 €'])->assertDontSee('Pendientes de cobro de la apertura');
        $view = fn () => Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id]);
        $view()->assertSee(['600,00 €', 'Incluye 600,00 € de antes del 01/01/2026', 'Incluye 200,00 € de antes del 01/01/2026', 'Segundo pago de 2025 · 300,00 €'])
            ->assertSeeInOrder(['En el libro', 'Cobrado antes del 01/01/2026', '600,00 €', 'Gastado antes del 01/01/2026', '200,00 €'])
            ->assertDontSee('Todavía no tiene cobros');
        $view()->assertActionHidden('delete')->assertDontSee('Pendientes de pago de la apertura');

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
     * One with that much come in and not spent when the first year opened, which had 50 € to be paid
     */
    private function aGrantWithMoneyLeft(int $cents = 40_000, bool $isSaid = true): Grant
    {
        return app(GrantServiceInterface::class)->create($this->grantData($this->anActivity('Jornadas de '.$cents)->id, data: [
            'reference' => '2025/'.$cents, 'grantedOn' => new DateTimeImmutable('2025-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents(100_000 - $cents), $isSaid ? [$this->pendingCalled('Factura vieja')] : []),
        ]), null);
    }
}
