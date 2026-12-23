<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * The entries of the ledger shared among grants
 */
final class GrantSharesTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_an_entry_is_shared_among_several_and_the_history_tells_it(): void
    {
        $this->firstYear();
        $one = $this->aGrant();
        $other = $this->aGrant($one->activityId, reference: '2026/99');
        $entry = $this->anEntry(cents: 10_000, grants: [$this->share($one, GrantShareKind::Spent, 6_000), $this->share($other, GrantShareKind::Spent, 4_000)]);
        $this->assertSame([[$one->id, 'spent', 6_000, 6_000], [$other->id, 'spent', 4_000, 4_000]], $this->stored($entry->id));

        $this->editEntry($entry->id, $this->entryData(cents: 10_000, grants: [$this->share($one, GrantShareKind::Repaid, 5_000)]));
        $this->assertSame([[$one->id, 'repaid', 5_000, 5_000]], $this->stored($entry->id));

        $this->deleteEntry($entry->id);
        $this->assertDatabaseCount('treasury_grant_shares', 0);

        $history = $this->history(ChangeSubject::Entry, $entry->id);
        $this->assertSame([
            'grant_spent Ayuntamiento · 2026/14: 6000 → -', 'grant_repaid Ayuntamiento · 2026/14: - → 5000', 'grant_spent Ayuntamiento · 2026/99: 4000 → -',
        ], $history[1][2]);
        $this->assertContains('grant_repaid Ayuntamiento · 2026/14: 5000 → -', $history[2][2]);
    }

    public function test_the_shares_never_go_past_the_amount_nor_when_it_is_lowered(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $shares = [$this->share($grant, GrantShareKind::Spent, 1_000)];

        $this->assertRefused(EntryRefusal::SharedTooMuch, fn () => $this->anEntry(cents: 999, grants: $shares));
        $entry = $this->anEntry(cents: 1_000, grants: $shares);
        $this->assertRefused(EntryRefusal::SharedTooMuch, fn () => $this->editEntry($entry->id, $this->entryData(cents: 999, grants: $shares)));

        // Both at once
        $lowered = $this->editEntry($entry->id, $this->entryData(cents: 999, grants: [$this->share($grant, GrantShareKind::Spent, 999)]));
        $this->assertSame(999, $lowered->grants->total()->cents);
    }

    public function test_what_somebody_shared_meanwhile_is_not_undone(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $entry = $this->anEntry();
        $this->editEntry($entry->id, $this->entryData(grants: [$this->share($grant, GrantShareKind::Spent, 500)]));

        $this->assertRefused(EntryRefusal::ChangedMeanwhile, fn () => app(EntryServiceInterface::class)->update($entry->id, $this->entryData(notes: 'Mía'), $entry->fingerprint(), null));
        $this->assertSame([[$grant->id, 'spent', 500, 500]], $this->stored($entry->id));
    }

    public function test_one_changed_since_it_was_read_is_not_deleted(): void
    {
        $this->firstYear();
        $entry = $this->anEntry();
        $this->editEntry($entry->id, $this->entryData(grants: [$this->share($this->aGrant(), GrantShareKind::Spent, 500)]));

        $this->assertRefused(EntryRefusal::ChangedMeanwhile, static fn () => app(EntryServiceInterface::class)->delete($entry->id, $entry->fingerprint(), null));
        $this->assertCount(1, $this->stored($entry->id));
    }

    public function test_an_expense_of_as_many_grants_as_there_may_be_takes_no_other(): void
    {
        $this->firstYear();
        $activity = $this->anActivity();
        $grants = array_map(fn (int $number): Grant => $this->aGrant($activity->id, reference: 'Convocatoria '.$number), range(0, GrantShareList::MAX));
        $entry = $this->anEntry(grants: array_map(fn (Grant $grant): GrantShare => $this->share($grant, GrantShareKind::Spent, 10), array_slice($grants, 1)));

        $this->assertRefused(EntryRefusal::TooManyGrants, fn () => $this->spend($grants[0], [$entry->id => 800]));
        $this->spend($grants[1], [$entry->id => 800]);
        $this->assertCount(GrantShareList::MAX, $this->stored($entry->id));
    }

    public function test_money_of_a_grant_comes_in_only_through_its_category(): void
    {
        $this->firstYear();
        $shares = [$this->share($this->aGrant(), GrantShareKind::Received, 1_000)];

        $this->assertRefused(EntryRefusal::GrantCategory, fn () => $this->anEntry(EntryKind::Income, grants: $shares));
        $entry = $this->anEntry(EntryKind::Income, categoryId: $this->usual('Subvenciones de la actividad'), grants: $shares);
        $this->assertSame(1_000, $entry->grants->total()->cents);
        $this->assertRefused(EntryRefusal::GrantCategory, fn () => $this->editEntry($entry->id, $this->entryData(EntryKind::Income, grants: $shares)));
        $this->editEntry($entry->id, $this->entryData(EntryKind::Income));
        $this->assertDatabaseCount('treasury_grant_shares', 0);
    }

    public function test_what_a_grant_takes_depends_on_its_status(): void
    {
        $this->firstYear();
        $spent = fn (Grant $grant): Entry => $this->anEntry(grants: [$this->share($grant, GrantShareKind::Spent, 1_000)]);
        $repaid = fn (Grant $grant): Entry => $this->anEntry(grants: [$this->share($grant, GrantShareKind::Repaid, 1_000)]);

        foreach ([GrantStatus::Requested, GrantStatus::Rejected, GrantStatus::Closed] as $status) {
            $grant = $this->aGrant(status: $status);
            $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $spent($grant));
            $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $repaid($grant));
        }

        $justified = $this->aGrant(status: GrantStatus::Justified);
        $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $spent($justified));
        $repaid($justified);
        $this->anEntry(EntryKind::Income, categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($justified, GrantShareKind::Received, 1_000)]);

        $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $this->anEntry(grants: [new GrantShare('0190a000-0000-7000-8000-000000000000', GrantShareKind::Spent, Money::fromCents(1))]));
    }

    public function test_what_was_justified_stays_shared_as_it_was(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $shares = [$this->share($grant, GrantShareKind::Spent, 500)];
        $entry = $this->anEntry(grants: $shares);
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified));

        // The rest of the entry changes
        $this->assertSame('Con nota', $this->editEntry($entry->id, $this->entryData(notes: 'Con nota', grants: $shares))->notes);
        foreach ([[], [$this->share($grant, GrantShareKind::Spent, 400)], [$this->share($grant, GrantShareKind::Repaid, 500)]] as $others) {
            $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $this->editEntry($entry->id, $this->entryData(notes: 'Con nota', grants: $others)));
        }
        $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $this->deleteEntry($entry->id));

        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted));
        $this->deleteEntry($entry->id);
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_a_year_that_is_not_open_keeps_its_shares(): void
    {
        $year = $this->firstYear('2025-01-01');
        $grant = $this->aGrant();
        $entry = $this->anEntry(on: '2025-02-01');
        $share = fn () => $this->editEntry($entry->id, $this->entryData(on: '2025-02-01', grants: [$this->share($grant, GrantShareKind::Spent, 500)]));

        $this->closed($year);
        $this->assertRefused(EntryRefusal::YearClosed, $share);
        $this->assertRefused(EntryRefusal::YearClosed, fn () => $this->spend($grant, [$entry->id => 1_000]));
        app(FiscalYearServiceInterface::class)->approve($year->id);
        $this->assertRefused(EntryRefusal::YearApproved, $share);
        $this->assertRefused(EntryRefusal::YearApproved, fn () => $this->spend($grant, [$entry->id => 1_000]));
    }

    public function test_a_reversal_undoes_the_shares_in_proportion_unless_told_otherwise(): void
    {
        [$grant, $entry] = $this->anApprovedShare(10_000, 6_000);

        $options = app(EntryServiceInterface::class)->reversalOptions($entry->id);
        $this->assertSame([[$grant->id, 'spent', 6_000]], $options?->grants->state());

        $half = $this->undo($entry, 5_000);
        $this->assertSame([[$grant->id, 'spent', 3_000, -3_000]], $this->stored($half->id));
        $this->assertSame([[$grant->id, 'spent', 3_000]], app(EntryServiceInterface::class)->reversalOptions($entry->id)?->grants->state());

        $this->undo($entry, 5_000);
        $this->assertSame(0, (int) TreasuryGrantShareModel::query()->where('grant_id', $grant->id)->sum('counted_cents'));
    }

    /**
     * @param  int  $undone  of an entry of 100 € with 60 € shared
     */
    #[DataProvider('undoneShares')]
    public function test_what_a_reversal_undoes_of_a_grant_has_to_fit(int $undone, int $ofTheGrant, bool $fits): void
    {
        [$grant, $entry] = $this->anApprovedShare(10_000, 6_000);
        $undo = fn (): Entry => $this->undo($entry, $undone, $ofTheGrant === 0 ? [] : [$this->share($grant, GrantShareKind::Spent, $ofTheGrant)]);

        if ($fits) {
            $this->assertSame($ofTheGrant, $undo()->grants->total()->cents);
        } else {
            $this->assertRefused(EntryRefusal::UndoneShares, $undo);
        }
    }

    /**
     * @return array<string, array{int, int, bool}>
     */
    public static function undoneShares(): array
    {
        return [
            'what was not of the grant' => [4_000, 0, true],
            'only what was of it' => [6_000, 6_000, true],
            'more than was of it' => [7_000, 6_001, false],
            'leaving more shared than there is left' => [5_000, 500, false],
            'just what fits' => [5_000, 1_000, true],
        ];
    }

    public function test_a_reversal_only_undoes_the_grants_of_what_it_undoes(): void
    {
        [$grant, $entry] = $this->anApprovedShare(10_000, 6_000);
        $other = $this->aGrant($grant->activityId, reference: '2026/99');

        $this->assertRefused(EntryRefusal::UndoneShares, fn () => $this->undo($entry, 1_000, [$this->share($other, GrantShareKind::Spent, 100)]));
        $this->assertRefused(EntryRefusal::UndoneShares, fn () => $this->undo($entry, 1_000, [$this->share($grant, GrantShareKind::Repaid, 100)]));

        // Changed afterwards, it has to fit as well
        $reversal = $this->undo($entry, 5_000);
        $change = fn (int $cents, int $ofTheGrant): Entry => $this->editEntry($reversal->id, $this->entryData(cents: $cents, on: '2026-02-01', notes: 'De más', grants: [$this->share($grant, GrantShareKind::Spent, $ofTheGrant)]));
        $this->assertRefused(EntryRefusal::UndoneShares, fn () => $change(9_000, 3_000));
        $change(9_000, 5_500);
        $this->assertSame([[$grant->id, 'spent', 5_500, -5_500]], $this->stored($reversal->id));
    }

    public function test_a_justified_grant_does_not_let_what_was_spent_be_undone(): void
    {
        [$grant, $entry] = $this->anApprovedShare(10_000, 6_000);
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified));

        $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $this->undo($entry, 5_000));
        $this->assertSame(4_000, $this->undo($entry, 4_000, [])->amount->cents);
    }

    public function test_several_expenses_are_spent_on_a_grant_at_once(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $other = $this->aGrant($grant->activityId, reference: '2026/99');
        $one = $this->anEntry(cents: 1_000);
        $shared = $this->anEntry(cents: 2_000, grants: [$this->share($other, GrantShareKind::Spent, 500), $this->share($grant, GrantShareKind::Spent, 300)]);

        $this->spend($grant, [$one->id => 1_000, $shared->id => 1_200]);

        $this->assertSame([[$grant->id, 'spent', 1_000, 1_000]], $this->stored($one->id));
        $this->assertEqualsCanonicalizing([[$other->id, 'spent', 500, 500], [$grant->id, 'spent', 1_500, 1_500]], $this->stored($shared->id));
        $this->assertSame(['updated', null, ['grant_spent Ayuntamiento · 2026/14: 300 → 1500']], $this->history(ChangeSubject::Entry, $shared->id)[1]);
    }

    public function test_what_is_offered_to_a_grant_is_what_the_ledger_lets_be_shared(): void
    {
        $this->firstYear();
        $entries = [
            $this->anEntry(EntryKind::Income),
            $this->anEntry(),
            $this->anEntry(EntryKind::Transfer, toAccountId: $this->anAccount('Caja de las jornadas')->id),
        ];

        foreach (GrantShareKind::cases() as $kind) {
            $taking = array_filter($entries, static fn (Entry $entry): bool => in_array($kind, $entry->shareKinds(), true));

            $this->assertEqualsCanonicalizing(array_column($taking, 'id'), TreasuryEntryModel::query()->takingShares($kind)->pluck('id')->all(), $kind->value);
        }
    }

    public function test_spending_several_at_once_is_all_or_nothing(): void
    {
        $this->firstYear();
        $grant = $this->aGrant();
        $entry = $this->anEntry(cents: 1_000);
        $income = $this->anEntry(EntryKind::Income);
        $repaid = $this->anEntry(cents: 1_000, grants: [$this->share($grant, GrantShareKind::Repaid, 100)]);

        $this->assertRefused(EntryRefusal::ChangedMeanwhile, fn () => $this->spend($grant, [$entry->id => 999]));
        $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $this->spend($grant, [$entry->id => 1_000, $income->id => 1_000]));
        $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $this->spend($grant, [$entry->id => 1_000, $repaid->id => 900]));
        $this->assertThrows(fn () => $this->spend($grant, [$entry->id => 1_000, '0190a000-0000-7000-8000-000000000000' => 1_000]), EntryNotFoundException::class);
        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Justified));
        $this->assertRefused(EntryRefusal::GrantUnavailable, fn () => $this->spend($grant, [$entry->id => 1_000]));

        $this->assertSame([], $this->stored($entry->id));
    }

    /**
     * An expense of a year approved since, part of it shared to a grant
     *
     * @return array{Grant, Entry}
     */
    private function anApprovedShare(int $cents, int $shared): array
    {
        $year = $this->firstYear('2025-01-01');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $grant = $this->aGrant();
        $entry = $this->anEntry(cents: $cents, on: '2025-02-01', grants: [$this->share($grant, GrantShareKind::Spent, $shared)]);
        $this->approved($year);

        return [$grant, $entry];
    }

    /**
     * @param  list<GrantShare>|null  $grants
     */
    private function undo(Entry $entry, int $cents, ?array $grants = null): Entry
    {
        return $this->reverse($entry->id, new ReversalDataDTO(
            new DateTimeImmutable('2026-02-01'),
            Money::fromCents($cents),
            'Contraasiento',
            'De más',
            $grants === null ? null : new GrantShareList($grants),
        ));
    }

    /**
     * @param  array<string, int>  $cents
     */
    private function spend(Grant $grant, array $cents): void
    {
        app(EntryServiceInterface::class)->spendOnGrant($grant->id, array_map(Money::fromCents(...), $cents), null);
    }

    /**
     * @return list<array{string, string, int, int}>
     */
    private function stored(string $entryId): array
    {
        return array_values(TreasuryGrantShareModel::query()->where('entry_id', $entryId)->orderBy('id')->get()
            ->map(static fn (TreasuryGrantShareModel $share): array => [$share->grant_id, $share->kind, $share->amount_cents, $share->counted_cents])
            ->all());
    }

    /**
     * @param  callable(): mixed  $write
     */
    private function assertRefused(EntryRefusal $reason, callable $write): void
    {
        $this->assertThrows($write(...), static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === $reason);
    }
}
