<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * What entries settle of what was pending, and what is left of it
 */
final class EntryPendingsTest extends ModuleTestCase
{
    use CreatesTreasury;
    use LazilyRefreshDatabase;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $before;

    private FiscalYear $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
        $this->before = $this->firstYear('2025-01-01');
        $this->now = app(FiscalYearServiceInterface::class)->openNext(null);
    }

    /**
     * @return array<string, array{int, bool, int, int, int}> paid, settled whole, settled, what counts, left
     */
    public static function payments(): array
    {
        return [
            'as much as was owed' => [9_000, false, 9_000, 0, 0],
            'a part' => [4_000, false, 4_000, 0, 5_000],
            'less, and nothing is left' => [8_500, true, 9_000, 500, 0],
            'more' => [9_500, false, 9_000, -500, 0],
            'more, saying nothing is left' => [9_500, true, 9_000, -500, 0],
        ];
    }

    #[DataProvider('payments')]
    public function test_only_the_difference_counts(int $paid, bool $whole, int $settled, int $counted, int $left): void
    {
        $pending = $this->aPending($this->before);

        $entry = $this->anEntry(cents: $paid, on: '2026-02-01', settles: $pending->id, whole: $whole);

        $this->assertSame([$settled, $counted, $left], [$entry->settles?->amount->cents, $entry->counted()->cents, $this->leftOf($pending->id)]);
        // The difference, in the category of the entry though the other was of another
        $this->assertSame($counted === 0 ? [] : ['Alquiler del local' => -$counted], $this->actualOf($this->now));
        $this->assertSame([-$paid, -$settled], [$this->stored($entry)->effect_cents, $this->stored($entry)->settled_cents]);
    }

    public function test_one_of_the_opening_is_settled_in_any_year(): void
    {
        $this->correct($this->opening([$this->accountId() => 10_000], pendings: [$this->pending(PendingDirection::Receivable, 'Patrocinio', 15_000)]));
        $id = TreasuryPendingModel::query()->sole()->id;

        $this->anEntry(EntryKind::Income, 5_000, '2025-02-01', settles: $id);
        $this->anEntry(EntryKind::Income, 9_000, '2026-02-01', settles: $id, whole: true);

        $this->assertSame([0, [], ['Donaciones' => -1_000]], [$this->leftOf($id), $this->actualOf($this->before), $this->actualOf($this->now)]);
    }

    public function test_it_is_refused_when_it_settles_nothing(): void
    {
        $pending = $this->aPending($this->before);

        $this->assertRefused(EntryRefusal::PendingNotYet, fn () => $this->anEntry(cents: 9_000, on: '2025-12-31', settles: $pending->id));
        $this->assertRefused(EntryRefusal::PendingUnavailable, fn () => $this->anEntry(EntryKind::Income, 9_000, '2026-02-01', settles: $pending->id));
        $this->assertRefused(EntryRefusal::PendingUnavailable, fn () => $this->anEntry(cents: 9_000, on: '2026-02-01', settles: '0197b1f0-0000-7000-8000-000000000009'));

        $this->anEntry(cents: 9_000, on: '2026-02-01', settles: $pending->id);
        $this->assertRefused(EntryRefusal::PendingSettled, fn () => $this->anEntry(cents: 100, on: '2026-02-02', settles: $pending->id));
    }

    public function test_what_came_in_of_a_grant_is_never_pending_and_what_it_pays_for_may_be(): void
    {
        $grant = $this->aGrant();
        $payable = $this->aPending($this->before, grantId: $grant->id);
        $receivable = $this->aPending($this->before, PendingDirection::Receivable);

        $this->assertRefused(EntryRefusal::SettlesAndShares, fn () => $this->anEntry(EntryKind::Income, 9_000, '2026-02-01', categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, 9_000)], settles: $receivable->id));
        // What a closing leaves to be paid is an expense, and giving money back is not paying it
        $this->assertRefused(EntryRefusal::RepaysNotItsOwn, fn () => $this->anEntry(cents: 9_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Repaid, 9_000)], settles: $payable->id));

        $entry = $this->anEntry(cents: 9_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 9_000)], settles: $payable->id);
        $this->assertSame(0, $entry->counted()->cents);
    }

    public function test_what_was_left_of_a_grant_is_settled_only_by_what_is_of_it(): void
    {
        [$grant, $left] = $this->aGrantWithMoneyLeft();
        $other = $this->aGrant();
        $bill = $this->billOfTheOpening();
        $repaid = $this->share($grant, GrantShareKind::Repaid, 5_000);

        $this->assertRefused(EntryRefusal::SettlesOfGrant, fn () => $this->anEntry(cents: 9_000, on: '2026-02-01', settles: $left));
        $this->assertRefused(EntryRefusal::SettlesOfGrant, fn () => $this->anEntry(cents: 9_000, on: '2026-02-01', grants: [$this->share($other, GrantShareKind::Repaid, 9_000)], settles: $left, whole: true));
        // Nor does what is given back settle anything else
        $this->assertRefused(EntryRefusal::RepaysNotItsOwn, fn () => $this->anEntry(cents: 9_000, on: '2026-02-01', grants: [$repaid], settles: $bill));

        // Of an entry shared to several, whatever each one is, only its part does
        $entry = $this->anEntry(cents: 9_000, on: '2026-02-01', grants: [$repaid, $this->share($other, GrantShareKind::Spent, 4_000)], settles: $left);
        $this->assertSame([5_000, 35_000], [$entry->settles?->amount->cents, $this->leftOf($left)]);

        // And a bill is paid whole, though a grant pays for a part of it
        $this->assertSame(9_000, $this->anEntry(cents: 9_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 4_000)], settles: $bill)->settles?->amount->cents);
    }

    public function test_interest_paid_with_what_is_given_back_settles_nothing(): void
    {
        [$grant, $left] = $this->aGrantWithMoneyLeft();

        $entry = $this->anEntry(cents: 32_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Repaid, 30_000)], settles: $left);
        $this->assertSame([30_000, -2_000, 10_000], [$entry->settles?->amount->cents, $entry->counted()->cents, $this->leftOf($left)]);

        // The rest is not asked for: said so, it counts, and it stays said when the entry is saved again
        $whole = $this->entryData(cents: 45_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Repaid, 30_000)], settles: $left, whole: true);
        $entry = $this->editEntry($entry->id, $whole);
        $this->assertSame([40_000, 0], [$entry->settles?->amount->cents, $this->leftOf($left)]);
    }

    public function test_undoing_what_was_given_back_undoes_first_what_went_past_what_was_pending(): void
    {
        [$grant, $left] = $this->aGrantWithMoneyLeft();
        $back = fn (int $cents): array => [$this->share($grant, GrantShareKind::Repaid, $cents)];
        $entry = $this->anEntry(cents: 52_000, on: '2026-02-01', grants: $back(50_000), settles: $left);
        $this->travelTo('2027-06-15 10:00:00');
        $this->approved($this->before);
        $this->approved($this->now);
        app(FiscalYearServiceInterface::class)->openNext(null);

        // 500 € were given back and 400 € were pending. Without 150 € of them, 350 € are still settled
        $first = $this->undo($entry, 15_000, '2027-02-01', $back(15_000));
        $this->assertSame(5_000, $this->leftOf($left));

        // As much undone, and less of it of the grant
        $this->editEntry($first->id, $this->entryData(cents: 15_000, on: '2027-02-01', notes: 'Error', grants: $back(14_000)));
        $this->assertSame(4_000, $this->leftOf($left));

        $this->undo($entry, 37_000, '2027-02-02', $back(36_000));
        $this->assertSame(40_000, $this->leftOf($left));
    }

    public function test_what_goes_past_what_was_left_of_the_grant_settles_nothing(): void
    {
        [$grant, $left] = $this->aGrantWithMoneyLeft(30_000);
        $back = fn (int $cents): EntryDataDTO => $this->entryData(cents: $cents, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Repaid, $cents)], settles: $left);

        $first = $this->entries()->create($back(10_000), new VoucherList, null);
        $second = $this->entries()->create($back(40_000), new VoucherList, null);
        $this->assertSame([10_000, 20_000, 0], [$first->settles?->amount->cents, $second->settles?->amount->cents, $this->leftOf($left)]);

        // Saved again it counts without itself
        $this->assertSame(20_000, $this->editEntry($second->id, $back(35_000))->settles?->amount->cents);
        $this->assertRefused(EntryRefusal::PendingSettled, fn () => $this->entries()->create($back(5_000), new VoucherList, null));

        $this->deleteEntry($first->id);
        $this->assertSame([30_000, 0], [$this->editEntry($second->id, $back(35_000))->settles?->amount->cents, $this->leftOf($left)]);
    }

    public function test_what_was_spent_of_it_is_not_left_to_be_given_back(): void
    {
        [$grant, $left] = $this->aGrantWithMoneyLeft(30_000);
        $this->anEntry(cents: 25_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 20_000)], settles: $left);

        $entry = $this->anEntry(cents: 20_000, on: '2026-02-02', grants: [$this->share($grant, GrantShareKind::Repaid, 20_000)], settles: $left);

        $this->assertSame([10_000, 0], [$entry->settles?->amount->cents, $this->leftOf($left)]);
    }

    public function test_entries_that_gave_money_back_are_linked_afterwards(): void
    {
        [$grant, $left] = $this->aGrantWithMoneyLeft();
        $entries = array_map(fn (int $cents): Entry => $this->anEntry(cents: $cents + 1_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Repaid, $cents)]), [10_000, 20_000]);

        $this->entries()->settlePending($left, $this->amounts($entries), null);
        $this->assertSame(10_000, $this->leftOf($left));

        // The rest of one of them spent on another grant changes nothing of it
        $this->entries()->spendOnGrant($this->aGrant()->id, [$entries[0]->id => Money::fromCents(1_000)], null);
        $this->assertSame(10_000, $this->leftOf($left));
        $this->assertRefused(EntryRefusal::SettlesOfGrant, fn () => $this->entries()->settlePending($left, $this->amounts([$this->anEntry(cents: 1_000, on: '2026-02-01')]), null));
    }

    /**
     * What is of no grant yet of some entries, given to one from the ledger
     */
    public function test_sharing_more_of_an_entry_to_the_grant_settles_more_of_what_was_left(): void
    {
        [$grant, $left] = $this->aGrantWithMoneyLeft();
        $data = fn (bool $isWhole): Entry => $this->anEntry(cents: 9_000, on: '2026-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 4_000)], settles: $left, whole: $isWhole);
        $entry = $data(false);
        $this->assertSame(36_000, $this->leftOf($left));

        $this->entries()->spendOnGrant($grant->id, [$entry->id => Money::fromCents(5_000)], null);
        $this->assertSame(31_000, $this->leftOf($left));

        // Nothing was to be left with one, and so it stays
        $whole = $data(true);
        $this->entries()->spendOnGrant($grant->id, [$whole->id => Money::fromCents(5_000)], null);
        $this->assertSame([31_000, 0], [$this->stored($whole)->settled_cents * -1, $this->leftOf($left)]);

        // What is settled of a bill does not depend on who pays for it
        $bill = $this->billOfTheOpening();
        $paid = $this->anEntry(cents: 9_000, on: '2026-02-01', settles: $bill);
        $this->entries()->spendOnGrant($grant->id, [$paid->id => Money::fromCents(9_000)], null);
        $this->assertSame(-9_000, $this->stored($paid)->settled_cents);
    }

    /**
     * Said in the page of the grant once some entries settle it: they keep what they settle, and from then on it is
     * what is of the grant
     */
    public function test_one_settled_before_it_was_said_to_be_of_a_grant_goes_on_by_its_rule(): void
    {
        [$grant, $left] = $this->aGrantWithMoneyLeft(isSaid: false);
        $plain = $this->anEntry(cents: 6_000, on: '2026-02-01', settles: $left);
        $data = $this->grantData($grant->activityId, data: ['grantedOn' => new DateTimeImmutable('2024-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents(60_000), [$left])]);
        $this->editGrant($grant->id, $data);
        $this->assertSame(34_000, $this->leftOf($left));

        $this->assertRefused(EntryRefusal::SettlesOfGrant, fn () => $this->editEntry($plain->id, $this->entryData(cents: 6_000, on: '2026-02-01', concept: 'Otro', settles: $left)));
        $this->entries()->spendOnGrant($grant->id, [$plain->id => Money::fromCents(6_000)], null);
        $this->assertSame(34_000, $this->leftOf($left));
    }

    public function test_changing_the_entry_changes_what_it_settles_and_nothing_else_does(): void
    {
        $pending = $this->aPending($this->before);
        $entry = $this->anEntry(cents: 9_500, on: '2026-02-01', settles: $pending->id);

        $this->editEntry($entry->id, $this->entryData(cents: 4_000, on: '2026-02-01', settles: $pending->id));
        $this->assertSame(5_000, $this->leftOf($pending->id));

        // More is owed since, and the entry is only told otherwise: it settles what it did
        $this->changePending($pending->id, 20_000);
        $this->editEntry($entry->id, $this->entryData(cents: 4_000, on: '2026-02-01', concept: 'Factura', settles: $pending->id));
        $this->assertSame(16_000, $this->leftOf($pending->id));

        $this->editEntry($entry->id, $this->entryData(cents: 4_000, on: '2026-02-01', concept: 'Factura', settles: $pending->id, whole: true));
        $this->assertSame([0, -16_000], [$this->leftOf($pending->id), $this->actualOf($this->now)['Alquiler del local']]);

        $this->editEntry($entry->id, $this->entryData(EntryKind::Transfer, 4_000, '2026-02-01', toAccountId: $this->anAccount('Caja')->id, concept: 'Factura', settles: $pending->id));
        $this->assertSame(20_000, $this->leftOf($pending->id));
        $this->assertContains('settles_pending: Luz de diciembre → -', $this->history(ChangeSubject::Entry, $entry->id)[4][2]);
    }

    public function test_it_may_settle_another_of_the_same_name_and_amount_instead(): void
    {
        [$one, $other] = [$this->aPending($this->before), $this->aPending($this->before)];
        $entry = $this->anEntry(cents: 9_000, on: '2026-02-01', settles: $one->id);

        $this->editEntry($entry->id, $this->entryData(cents: 9_000, on: '2026-02-01', settles: $other->id));

        $this->assertSame([9_000, 0], [$this->leftOf($one->id), $this->leftOf($other->id)]);
        $this->assertSame(['settles_pending: Luz de diciembre (1) → Luz de diciembre (2)'], $this->history(ChangeSubject::Entry, $entry->id)[1][2]);

        // Saved as it was, there is nothing to tell
        $this->editEntry($entry->id, $this->entryData(cents: 9_000, on: '2026-02-01', settles: $other->id));
        $this->assertCount(2, $this->history(ChangeSubject::Entry, $entry->id));
    }

    public function test_deleting_it_leaves_it_pending_again(): void
    {
        $pending = $this->aPending($this->before);
        $entry = $this->anEntry(cents: 8_000, on: '2026-02-01', settles: $pending->id, whole: true);

        $this->deleteEntry($entry->id);

        $this->assertSame(9_000, $this->leftOf($pending->id));
        $this->assertContains('settled_amount: 9000 → -', $this->history(ChangeSubject::Entry, $entry->id)[1][2]);
    }

    public function test_a_reversal_leaves_pending_first_what_was_settled(): void
    {
        [$pending, $entry, $year] = $this->anApprovedPayment(9_500);

        $first = $this->undo($entry, 4_000, '2027-02-01');
        $this->assertSame([4_000, 0], [$this->leftOf($pending), $first->counted()->cents]);

        $last = $this->undo($entry, 5_500, '2027-02-02');
        $this->assertSame([9_000, 500], [$this->leftOf($pending), $last->counted()->cents]);
        $this->assertSame(['Alquiler del local' => -500], $this->actualOf($year));
    }

    public function test_the_reversal_that_undoes_the_last_of_it_leaves_it_all_pending(): void
    {
        [$pending, $entry] = $this->anApprovedPayment(8_000, whole: true);

        $first = $this->undo($entry, 3_000, '2027-02-01');
        $this->undo($entry, 5_000, '2027-02-02');
        $this->assertSame(9_000, $this->leftOf($pending));

        // Undoing less, the other one still undoes what it did
        $this->editEntry($first->id, $this->entryData(cents: 1_000, on: '2027-02-01', notes: 'Error'));
        $this->assertSame(7_000, $this->leftOf($pending));
    }

    public function test_a_reversal_stays_once_what_it_left_pending_is_settled_otherwise(): void
    {
        [$pending, $entry] = $this->anApprovedPayment(9_000);
        $reversal = $this->undo($entry, 9_000, '2027-02-01');
        $this->anEntry(cents: 9_000, on: '2027-02-02', settles: $pending);

        $this->assertRefused(EntryRefusal::PendingSettled, fn () => $this->deleteEntry($reversal->id));
        $this->assertRefused(EntryRefusal::PendingSettled, fn () => $this->editEntry($reversal->id, $this->entryData(cents: 1_000, on: '2027-02-01', notes: 'Error')));
    }

    public function test_several_entries_settle_it_at_once_until_nothing_is_left(): void
    {
        $pending = $this->aPending($this->before, PendingDirection::Receivable, 5_000, 'Cuotas de 2025');
        $entries = array_map(fn (int $cents): Entry => $this->anEntry(EntryKind::Income, $cents, '2026-02-01'), [2_000, 2_000, 2_000]);

        $this->entries()->settlePending($pending->id, $this->amounts($entries), null);

        $this->assertSame(0, $this->leftOf($pending->id));
        $this->assertSame(['Donaciones' => 1_000], $this->actualOf($this->now));
        $this->assertRefused(EntryRefusal::ChangedMeanwhile, fn () => $this->entries()->settlePending($pending->id, $this->amounts($entries), null));
    }

    public function test_none_does_when_one_of_them_cannot(): void
    {
        $pending = $this->aPending($this->before, PendingDirection::Receivable, 2_000);
        $entries = array_map(fn (int $cents): Entry => $this->anEntry(EntryKind::Income, $cents, '2026-02-01'), [2_000, 2_000]);

        $this->assertRefused(EntryRefusal::PendingSettled, fn () => $this->entries()->settlePending($pending->id, $this->amounts($entries), null));
        $this->assertSame(2_000, $this->leftOf($pending->id));
    }

    public function test_saved_again_it_settles_what_there_is_now(): void
    {
        $pending = $this->aPending($this->before, PendingDirection::Receivable, 10_000, 'Cuotas de 2025');
        $entries = array_map(fn (string $on): Entry => $this->anEntry(EntryKind::Income, 4_000, $on, settles: $pending->id), ['2026-02-01', '2026-02-02', '2026-02-03']);
        $this->assertSame([2_000, 2_000], [$entries[2]->settles?->amount->cents, $entries[2]->counted()->cents]);

        // The first one is gone, so there is room for the whole of the last one
        $this->deleteEntry($entries[0]->id);
        $after = $this->editEntry($entries[2]->id, $this->entryData(EntryKind::Income, 4_000, '2026-02-03', concept: 'Cuota', settles: $pending->id));

        $this->assertSame([4_000, 0, 2_000], [$after->settles?->amount->cents, $after->counted()->cents, $this->leftOf($pending->id)]);
    }

    public function test_settled_whole_it_stays_so_when_more_was_owed_after_all(): void
    {
        $pending = $this->aPending($this->before);
        $entry = $this->anEntry(cents: 8_500, on: '2026-02-01', settles: $pending->id, whole: true);
        $this->changePending($pending->id, 10_000);

        $after = $this->editEntry($entry->id, $this->entryData(cents: 8_500, on: '2026-02-01', concept: 'Luz', settles: $pending->id, whole: true));

        $this->assertSame([10_000, 1_500, 0], [$after->settles?->amount->cents, $after->counted()->cents, $this->leftOf($pending->id)]);
    }

    public function test_a_reversal_told_otherwise_undoes_what_it_did(): void
    {
        [$pending, $entry] = $this->anApprovedPayment(8_000, whole: true);
        $first = $this->undo($entry, 3_000, '2027-02-01');
        $last = $this->undo($entry, 5_000, '2027-02-02');
        $this->assertSame([3_000, 6_000], [$first->settles?->amount->cents, $last->settles?->amount->cents]);
        $this->deleteEntry($first->id);

        $this->editEntry($last->id, $this->entryData(cents: 5_000, on: '2027-02-02', notes: 'Otro motivo'));

        $this->assertSame([6_000, 6_000], [$this->stored($last)->settled_cents, $this->leftOf($pending)]);
    }

    public function test_the_oldest_settles_first_whatever_the_order_they_were_written_in(): void
    {
        $pending = $this->aPending($this->before, PendingDirection::Receivable, 5_000, 'Cuotas de 2025');
        $entries = array_map(fn (string $on): Entry => $this->anEntry(EntryKind::Income, 3_000, $on), ['2026-03-01', '2026-02-01']);

        $this->entries()->settlePending($pending->id, $this->amounts($entries), null);

        $this->assertSame([2_000, 3_000], [$this->stored($entries[0])->settled_cents, $this->stored($entries[1])->settled_cents]);
    }

    /**
     * Paid in 2026, which is approved, and 2027 is open
     *
     * @return array{string, Entry, FiscalYear}
     */
    private function anApprovedPayment(int $cents, bool $whole = false): array
    {
        $pending = $this->aPending($this->before);
        $entry = $this->anEntry(cents: $cents, on: '2026-02-01', settles: $pending->id, whole: $whole);
        $this->travelTo('2027-06-15 10:00:00');
        $this->approved($this->before);
        $this->approved($this->now);

        return [$pending->id, $entry, app(FiscalYearServiceInterface::class)->openNext(null)];
    }

    /**
     * One with that much come in and not spent when the first year opened, which had it to be paid
     *
     * @return array{Grant, string}
     */
    private function aGrantWithMoneyLeft(int $cents = 40_000, bool $isSaid = true): array
    {
        $this->correct($this->opening([$this->accountId() => 100_000], pendings: [$this->pending(PendingDirection::Payable, 'Sin gastar', $cents), $this->pending(PendingDirection::Payable, 'Factura', 20_000)]));
        $left = $this->pendingCalled('Sin gastar');

        return [app(GrantServiceInterface::class)->create($this->grantData($this->anActivity('Jornadas '.$cents)->id, data: [
            'grantedOn' => new DateTimeImmutable('2024-10-01'), 'before' => new GrantBefore(Money::fromCents(100_000), Money::fromCents(100_000 - $cents), $isSaid ? [$left] : []),
        ]), null), $left];
    }

    private function billOfTheOpening(): string
    {
        return $this->pendingCalled('Factura');
    }

    /**
     * @param  list<GrantShare>  $grants
     */
    private function undo(Entry $entry, int $cents, string $on, array $grants = []): Entry
    {
        return $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable($on), Money::fromCents($cents), 'Contraasiento', 'Error', new GrantShareList($grants)));
    }

    private function changePending(string $id, int $cents): void
    {
        TreasuryPendingModel::query()->findOrFail($id)->update(['amount_cents' => $cents]);
    }

    /**
     * What counts in the result of a year, by category
     *
     * @return array<string, int>
     */
    private function actualOf(FiscalYear $year): array
    {
        $actual = [];

        foreach (app(SettlementServiceInterface::class)->ofYear($year->id)->lines as $line) {
            if ($line->actual->cents !== 0) {
                $actual[$line->name] = $line->actual->cents;
            }
        }

        return $actual;
    }

    /**
     * @param  list<Entry>  $entries
     * @return array<string, Money>
     */
    private function amounts(array $entries): array
    {
        return array_combine(array_column($entries, 'id'), array_column($entries, 'amount'));
    }

    private function stored(Entry $entry): TreasuryEntryModel
    {
        return TreasuryEntryModel::query()->findOrFail($entry->id);
    }

    private function accountId(): string
    {
        return $this->entryData()->accountId;
    }

    private function entries(): EntryServiceInterface
    {
        return app(EntryServiceInterface::class);
    }

    private function assertRefused(EntryRefusal $reason, Closure $change): void
    {
        $this->assertThrows($change, static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === $reason);
    }
}
