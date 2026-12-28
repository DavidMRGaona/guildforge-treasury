<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\GrantFiguresDTO;
use Modules\Treasury\Application\Services\BalanceCheckStandingsInterface;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\Repositories\AnnualAccountsRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\OpeningRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\ActivityOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceSheet;
use Modules\Treasury\Domain\ValueObjects\Accounts\BudgetOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\CategoryResult;
use Modules\Treasury\Domain\ValueObjects\Accounts\CheckedBalance;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantRecognition;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantRemainder;
use Modules\Treasury\Domain\ValueObjects\Accounts\IncomeStatement;
use Modules\Treasury\Domain\ValueObjects\Accounts\OpeningToPay;
use Modules\Treasury\Domain\ValueObjects\Accounts\PlannedCategory;
use Modules\Treasury\Domain\ValueObjects\Accounts\PublicFunding;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\MoneyLeftOver;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryWriteOffModel;

/**
 * The accounts of a year as the ledger says them now. It starts from the accounts of the year before
 * as they were approved, never worked out again, so what somebody changes in a grant or a catalogue
 * later counts once, in the year that is closed next.
 *
 * The balance sheet and the result are worked out apart (BalanceSheet::gap()): the first from what
 * there is on the last day, the second from what counts in the year.
 */
final readonly class AnnualAccountsCalculator
{
    public function __construct(
        private FiscalYearRepositoryInterface $years,
        private AnnualAccountsRepositoryInterface $accounts,
        private OpeningRepositoryInterface $openings,
        private BudgetRepositoryInterface $budgets,
        private TreasuryBalancesInterface $balances,
        private BalanceCheckStandingsInterface $checks,
        private GrantFiguresInterface $figures,
    ) {}

    /**
     * @throws AnnualAccountsUnavailableException when the ones it starts from cannot be read
     */
    public function of(FiscalYear $year): AnnualAccounts
    {
        $before = $year->isFirst() ? null : $this->before($year);
        $ofGrants = OpeningOfGrants::until($year);
        $grants = $this->grants($year, $before, $ofGrants);
        $figures = new YearFigures;

        $this->addTheLedger($figures, $year);
        $this->addWhatIsPending($figures, $year);
        $this->addTheGrants($figures, $year, $grants, $ofGrants);

        $categories = TreasuryCategoryModel::query()->where('type', '!=', CategoryType::Equity->value)->get()->keyBy('id')->all();
        $result = new IncomeStatement($this->results($figures, $categories));
        $opening = $this->openings->of((string) $this->years->first()?->id);

        return new AnnualAccounts(
            year: $year->label,
            startsOn: $year->startsOn,
            endsOn: $year->endsOn,
            result: $result,
            balance: new BalanceSheet(
                $this->balanceItems($year, $grants),
                $before?->balance->socialFund ?? $opening->socialFund(),
                $before instanceof AnnualAccounts ? $before->balance->earlierSurplus->plus($before->balance->surplus) : Money::zero(),
                $result->surplus(),
            ),
            budget: $this->budgetOf($year, $result, $categories),
            activities: $this->activities($figures, $before, $categories),
            grants: $grants,
            checks: $this->checkedBalances($year->endsOn),
            publicFunding: $this->publicFunding($year, $result),
            opening: $year->isFirst() ? $this->openingItems($opening) : [],
        );
    }

    /**
     * What is left over of a grant with all there is until now, and what closing it does with it
     */
    public function leftOverOf(string $grantId): MoneyLeftOver
    {
        $last = $this->years->last();
        // What each year earned is not asked here, so the accounts of the one before are not needed
        $outcome = $last instanceof FiscalYear
            ? array_find($this->grants($last, null, OpeningOfGrants::until($last)), static fn (GrantOutcome $grant): bool => $grant->grantId === $grantId)
            : null;

        return $outcome?->remainder?->left() ?? MoneyLeftOver::of(Money::zero(), Money::zero(), Money::zero());
    }

    /**
     * Those of the year before. Years are closed in order, so the ones it was approved with are there
     * when this one is closed; until then this one is only shown, over what the other says now.
     */
    private function before(FiscalYear $year): ?AnnualAccounts
    {
        $previous = $this->years->containing($year->startsOn->modify('-1 day'));

        if (! $previous instanceof FiscalYear) {
            return null;
        }

        return $previous->isOpen() || $previous->isOutdated ? $this->of($previous) : $this->accounts->of($previous->id);
    }

    /**
     * What entries do, but what settles something pending
     */
    private function addTheLedger(YearFigures $figures, FiscalYear $year): void
    {
        $rows = TreasuryEntryModel::query()->toBase()
            ->where('fiscal_year_id', $year->id)
            ->whereIn('kind', [EntryKind::Income->value, EntryKind::Expense->value])
            ->groupBy('category_id', 'activity_id')
            ->select('category_id', 'activity_id')
            ->selectRaw('sum(effect_cents - settled_cents) as cents')
            ->get();

        foreach ($rows as $row) {
            $figures->book((string) $row->category_id, $row->activity_id === null ? null : (string) $row->activity_id, (int) $row->cents);
        }
    }

    /**
     * What the year leaves to collect and to pay, and what was given up in it
     */
    private function addWhatIsPending(YearFigures $figures, FiscalYear $year): void
    {
        $pendings = TreasuryPendingModel::query()->where('fiscal_year_id', $year->id)->where('origin', PendingOrigin::Closing->value)->get();

        foreach ($pendings as $pending) {
            $figures->adjust((string) $pending->category_id, $pending->activity_id, $pending->isReceivable() ? $pending->amount_cents : -$pending->amount_cents);
        }

        foreach (TreasuryWriteOffModel::query()->with('pending')->where('fiscal_year_id', $year->id)->get() as $writeOff) {
            $figures->adjust($writeOff->category_id, $writeOff->pending->activity_id, $writeOff->pending->isReceivable() ? -$writeOff->amount_cents : $writeOff->amount_cents);
        }
    }

    /**
     * What came in of each grant counts as what is earned of it instead, and what was given back, as
     * what had counted in another year
     *
     * @param  list<GrantOutcome>  $grants
     */
    private function addTheGrants(YearFigures $figures, FiscalYear $year, array $grants, OpeningOfGrants $opening): void
    {
        $reserved = TreasuryCategoryModel::query()->where('reserved', ReservedCategory::Grants->value)->value('id');
        $activities = TreasuryGrantModel::query()->pluck('activity_id', 'id');
        $costs = [];

        foreach ($grants as $grant) {
            // What it earned, over what it is income of, is what giving it back cost
            $costs[$grant->grantId] = $grant->income->minus($this->earnedIn($grant))->cents;

            if (is_string($reserved)) {
                $figures->adjust($reserved, $this->text($activities->get($grant->grantId)), $grant->income->cents);
            }
        }

        $rows = TreasuryGrantShareModel::query()->toBase()->from('treasury_grant_shares as shares')
            ->join('treasury_entries as entries', 'entries.id', '=', 'shares.entry_id')
            ->where('entries.fiscal_year_id', $year->id)
            ->whereIn('shares.kind', [GrantShareKind::Received->value, GrantShareKind::Repaid->value])
            ->groupBy('shares.grant_id', 'shares.kind', 'entries.category_id', 'entries.activity_id')
            ->orderBy('entries.category_id')
            ->orderBy('entries.activity_id')
            ->select('shares.grant_id', 'shares.kind', 'entries.category_id', 'entries.activity_id')
            ->selectRaw('sum(shares.counted_cents) as cents')
            ->get();

        foreach ($rows as $row) {
            $cents = (int) $row->cents;

            if ($row->kind === GrantShareKind::Repaid->value) {
                // The cost stays where it was paid, up to what it is; the rest was owed already. Undone, it goes from there
                $cost = $cents < 0 ? min(0, max($costs[(string) $row->grant_id] ?? 0, $cents)) : max(0, min($costs[(string) $row->grant_id] ?? 0, $cents));
                $costs[(string) $row->grant_id] = ($costs[(string) $row->grant_id] ?? 0) - $cost;
                $cents = -($cents - $cost);
            }

            $figures->adjust((string) $row->category_id, $this->text($row->activity_id), -$cents);
        }

        // Shared to nobody, and of the grant all the same
        foreach ($opening->overInYear as $over) {
            $figures->adjust($over['category'], $over['activity'], -$over['cents']);
        }
    }

    /**
     * What was earned of it in the year, less what was lost of other ones
     */
    private function earnedIn(GrantOutcome $grant): Money
    {
        return $grant->earned->minus($grant->earnedBefore);
    }

    /**
     * Every grant with something until the end of the year, by who gives it, and those the accounts of
     * the year before leave something of
     *
     * @return list<GrantOutcome>
     */
    private function grants(FiscalYear $year, ?AnnualAccounts $before, OpeningOfGrants $opening): array
    {
        $until = $this->figures->untilYear($year->id);
        $inYear = $this->figures->ofYear($year->id);
        $pending = $this->pendingSpentOn($year);
        $left = array_filter($before->grants ?? [], static fn (GrantOutcome $was): bool => array_any([$was->earned, $was->position, $was->already], static fn (Money $amount): bool => $amount->cents !== 0));
        $ids = array_values(array_unique([...array_keys($until), ...array_keys($pending), ...array_keys($opening->toCollect), ...array_map(static fn (GrantOutcome $was): string => $was->grantId, $left)]));
        $inAll = $this->figures->ofEach($ids);
        $last = $this->years->last();
        $pendingInAll = $last instanceof FiscalYear && $last->id !== $year->id ? $this->pendingSpentOn($last) : $pending;
        $toPay = OpeningOfGrantsToPay::until($year);
        $toPayInAll = $last instanceof FiscalYear && $last->id !== $year->id ? OpeningOfGrantsToPay::until($last) : $toPay;
        [$lostBefore, $againBefore] = $this->ofTheOpeningBefore($year, $before);
        $outcomes = [];

        $grants = TreasuryGrantModel::query()
            ->with('activity')
            ->whereKey($ids)
            ->orderBy('granter')
            ->orderBy('reference')
            ->orderBy('id')
            ->get();

        foreach ($grants as $grant) {
            $was = $before?->grant($grant->id);
            $status = GrantStatus::from($grant->status);
            $figures = $until[$grant->id] ?? new GrantFiguresDTO(null, Money::zero(), Money::zero(), Money::zero());
            $moved = $inYear[$grant->id] ?? new GrantFiguresDTO(null, Money::zero(), Money::zero(), Money::zero());
            // The opening has both: of what settles the second, only what is over it comes in now
            $already = $figures->receivedBefore->plus(Money::fromCents($opening->toCollect[$grant->id] ?? 0));
            $counted = static fn (GrantFiguresDTO $figures, int $over): Money => $figures->received->minus($figures->collected)->plus(Money::fromCents($over));
            $received = $counted($figures, ($opening->toCollect[$grant->id] ?? 0) + ($opening->over[$grant->id] ?? 0));
            $receivedInYear = $counted($moved, $opening->overInYearOf($grant->id));
            $spent = $figures->spent->minus($figures->spentBefore)->plus(Money::fromCents($pending[$grant->id] ?? 0));
            // What the accounts of the year before left, from what is known now of what had come in by then:
            // said since, or taken back, it is as if they had started from it
            $earnedBefore = ($was->position ?? Money::zero())->plus($received->minus($receivedInYear))->minus($figures->repaid->minus($moved->repaid));
            $counts = new GrantRecognition(
                granted: $grant->granted() ?? Money::zero(),
                isGrantedByThen: $grant->granted_on !== null && $grant->granted_on->format('Y-m-d') <= $year->endsOn->format('Y-m-d'),
                isClosed: $status === GrantStatus::Closed,
                received: $received,
                spent: $spent->plus($figures->spentBefore),
                repaid: $figures->repaid,
                receivedInYear: $receivedInYear,
                repaidInYear: $moved->repaid,
                receivedInAll: $counted($inAll[$grant->id], ($opening->toCollect[$grant->id] ?? 0) + ($opening->overInAll[$grant->id] ?? 0) - ($opening->lostInAll[$grant->id] ?? 0)),
                repaidInAll: $inAll[$grant->id]->repaid,
                spentInAll: $inAll[$grant->id]->spent->plus(Money::fromCents($pendingInAll[$grant->id] ?? 0)),
                earnedBefore: $earnedBefore,
                already: $already,
                lost: Money::fromCents($opening->lost[$grant->id] ?? 0),
                lostInAll: Money::fromCents($opening->lostInAll[$grant->id] ?? 0),
                toPay: new OpeningToPay(
                    Money::fromCents($toPay->left[$grant->id] ?? 0),
                    Money::fromCents($toPayInAll->left[$grant->id] ?? 0),
                    Money::fromCents($toPay->repaidInYear[$grant->id] ?? 0),
                ),
            );
            $outcomes[] = new GrantOutcome(
                grantId: $grant->id,
                granter: $grant->granter,
                reference: $grant->reference,
                activity: $grant->activity->name,
                status: $status,
                granted: $grant->granted(),
                grantedOn: $grant->granted_on === null ? null : new DateTimeImmutable($grant->granted_on->format('Y-m-d')),
                received: $moved->received,
                spent: $spent->minus($was->spentUntil ?? Money::zero()),
                repaid: $moved->repaid,
                receivedUntil: $figures->received->minus($figures->receivedBefore),
                spentUntil: $spent,
                repaidUntil: $figures->repaid,
                income: $counts->income(),
                earnedBefore: $earnedBefore,
                earned: $counts->earned(),
                position: $counts->position(),
                already: $already,
                spentBefore: $figures->spentBefore,
                remainder: new GrantRemainder(
                    letGo: $counts->letGo(),
                    letGoInYear: $counts->letGo()->minus($was?->letGo(Money::fromCents($lostBefore[$grant->id] ?? 0), Money::fromCents($againBefore[$grant->id] ?? 0)) ?? Money::zero()),
                    ofTheOpening: $counts->leftOfTheOpening(),
                    // Of what the opening had, what neither came in nor was lost
                    toCome: Money::fromCents(($opening->toCollect[$grant->id] ?? 0) + ($opening->over[$grant->id] ?? 0) - ($opening->lost[$grant->id] ?? 0))->minus($figures->collected),
                ),
            );
        }

        return $outcomes;
    }

    /**
     * What had been lost of what the opening had to be collected, and what was pending again of what it
     * had to be paid, for the grants closed in a copy: it does not say it
     *
     * @return array{array<string, int>, array<string, int>} cents, by grant
     */
    private function ofTheOpeningBefore(FiscalYear $year, ?AnnualAccounts $before): array
    {
        if (! array_any($before->grants ?? [], static fn (GrantOutcome $was): bool => $was->status === GrantStatus::Closed && ! $was->remainder instanceof GrantRemainder)) {
            return [[], []];
        }

        $previous = $this->years->containing($year->startsOn->modify('-1 day'));

        return $previous instanceof FiscalYear ? [OpeningOfGrants::until($previous)->lost, OpeningOfGrantsToPay::until($previous)->left] : [[], []];
    }

    /**
     * What each grant pays for of what is pending: it is spent already while it waits, and once paid
     * what was paid of it stays so, though nobody shared the payment to the grant. What was shared,
     * to it or to another, is with the rest of the shares and never counts twice.
     *
     * @return array<string, int> cents, by grant
     */
    private function pendingSpentOn(FiscalYear $year): array
    {
        $cents = [];

        foreach ($this->pendingsUntil($year) as $pending) {
            // What was left of one in the opening is not spent yet: what is, says so
            if ($pending->grant_id !== null && ! $pending->isReceivable() && ! $pending->isOfOpening()) {
                $cents[$pending->grant_id] = ($cents[$pending->grant_id] ?? 0) + $this->leftOf($pending);
            }
        }

        // What a year already ended says of an entry and what undid it is of that year or an earlier one
        $entries = fn (): QueryBuilder => TreasuryEntryModel::query()->toBase()->from('treasury_entries as entries')
            ->join('treasury_entries as originals', static fn (JoinClause $join): JoinClause => $join->on('originals.id', '=', DB::raw('coalesce(entries.reverses_entry_id, entries.id)')))
            ->join('treasury_pendings as pendings', 'pendings.id', '=', 'originals.settles_pending_id')
            ->whereNotNull('pendings.grant_id')
            ->where('pendings.direction', PendingDirection::Payable->value)
            ->where('pendings.origin', PendingOrigin::Closing->value)
            ->whereIn('entries.fiscal_year_id', $this->yearsUntil($year));
        $shared = $entries()
            ->join('treasury_grant_shares as shares', 'shares.entry_id', '=', 'entries.id')
            ->where('shares.kind', GrantShareKind::Spent->value)
            ->groupBy('originals.id')
            ->select('originals.id')
            ->selectRaw('sum(shares.counted_cents) as in_all')
            ->selectRaw('sum(case when shares.grant_id = pendings.grant_id then shares.counted_cents else 0 end) as of_its_own')
            ->get()
            ->keyBy('id');
        $paid = $entries()
            ->groupBy('originals.id', 'pendings.grant_id')
            ->select('originals.id', 'pendings.grant_id')
            ->selectRaw('sum(entries.effect_cents) as paid')
            ->selectRaw('sum(entries.settled_cents) as settled')
            ->get();

        foreach ($paid as $entry) {
            [$amount, $settled] = [abs($this->cents($entry->paid)), abs($this->cents($entry->settled))];
            $shares = $shared->get($entry->id);
            // Paid with less it was worth less, and paid with more the rest is an expense like any other
            $unshared = min(min($amount, $settled) - $this->cents($shares?->of_its_own), $amount - $this->cents($shares?->in_all));
            $cents[(string) $entry->grant_id] = ($cents[(string) $entry->grant_id] ?? 0) + max(0, $unshared);
        }

        return $cents;
    }

    /**
     * Everything pending of the year and of those before, with what was settled and given up until
     * it ended: what came later was still to come
     *
     * @return Collection<int, TreasuryPendingModel>
     */
    private function pendingsUntil(FiscalYear $year): Collection
    {
        $byThen = $this->yearsUntil($year);

        return TreasuryPendingModel::query()
            ->with('fiscalYear')
            ->whereIn('fiscal_year_id', $byThen)
            ->withSum(['entries as settled_by_then' => static fn (Builder $entries): Builder => $entries->whereIn('fiscal_year_id', $byThen)], 'settled_cents')
            ->withSum(['writeOffs as given_up_by_then' => static fn (Builder $writeOffs): Builder => $writeOffs->whereIn('fiscal_year_id', $byThen)], 'amount_cents')
            ->get()
            ->sortBy(static fn (TreasuryPendingModel $pending): array => [$pending->fiscalYear->position, $pending->isOfOpening() ? 0 : 1, $pending->sort, $pending->id]);
    }

    private function settledOf(TreasuryPendingModel $pending): int
    {
        return abs($this->cents($pending->getAttribute('settled_by_then')));
    }

    private function leftOf(TreasuryPendingModel $pending): int
    {
        return $pending->amount_cents - $this->settledOf($pending) - $this->cents($pending->getAttribute('given_up_by_then'));
    }

    /**
     * @return Builder<TreasuryFiscalYearModel>
     */
    private function yearsUntil(FiscalYear $year): Builder
    {
        return TreasuryFiscalYearModel::query()->select('id')->where('position', '<=', $year->position);
    }

    /**
     * What the first year started with, as it is called now
     *
     * @return list<BalanceItem>
     */
    private function openingItems(Opening $opening): array
    {
        $items = [];

        foreach (TreasuryAccountModel::query()->orderBy('sort')->orderBy('id')->get(['id', 'name']) as $account) {
            if ($opening->balanceOf($account->id)->cents !== 0) {
                $items[] = $this->accountItem($account, $opening->balanceOf($account->id));
            }
        }

        foreach ($opening->equity as $position) {
            $items[] = new BalanceItem($this->sectionOf($position->kind), $position->name->value, $position->amount, id: $position->categoryId);
        }

        foreach ($opening->pendings as $pending) {
            $items[] = new BalanceItem($pending->direction === PendingDirection::Receivable ? BalanceSection::Receivables : BalanceSection::Payables, $pending->concept, $pending->amount, id: $pending->id);
        }

        return $items;
    }

    private function accountItem(TreasuryAccountModel $account, Money $balance): BalanceItem
    {
        return $balance->isNegative()
            ? new BalanceItem(BalanceSection::Overdrafts, $account->name, Money::zero()->minus($balance), id: $account->id)
            : new BalanceItem(BalanceSection::Treasury, $account->name, $balance, id: $account->id);
    }

    private function sectionOf(EquityKind $kind): BalanceSection
    {
        return match ($kind) {
            EquityKind::Deposit => BalanceSection::Deposits,
            EquityKind::Loan => BalanceSection::Loans,
            EquityKind::ThirdParty => BalanceSection::ThirdParties,
        };
    }

    /**
     * @param  list<GrantOutcome>  $grants
     * @return list<BalanceItem>
     */
    private function balanceItems(FiscalYear $year, array $grants): array
    {
        $items = [];
        $accounts = $this->balances->accounts($year->endsOn);

        foreach (TreasuryAccountModel::query()->orderBy('sort')->orderBy('id')->get(['id', 'name']) as $account) {
            $balance = $accounts[$account->id];

            if ($balance->cents !== 0) {
                $items[] = $this->accountItem($account, $balance);
            }
        }

        $equity = $this->balances->equity($year->endsOn);

        foreach (TreasuryCategoryModel::query()->whereKey(array_keys($equity))->orderBy('name')->orderBy('id')->get() as $category) {
            if ($equity[$category->id]->cents !== 0) {
                $kind = EquityKind::from((string) $category->equity_kind);
                $isAdvance = $kind === EquityKind::ThirdParty && $equity[$category->id]->isNegative();
                $items[] = $isAdvance
                    ? new BalanceItem(BalanceSection::ThirdPartyAdvances, $category->name, Money::zero()->minus($equity[$category->id]), id: $category->id)
                    : new BalanceItem($this->sectionOf($kind), $category->name, $equity[$category->id], id: $category->id);
            }
        }

        foreach ($this->pendingsUntil($year) as $pending) {
            if ($this->leftOf($pending) !== 0) {
                $items[] = new BalanceItem(
                    $pending->isReceivable() ? BalanceSection::Receivables : BalanceSection::Payables,
                    $pending->concept,
                    Money::fromCents($this->leftOf($pending)),
                    $pending->isOfOpening() ? null : $pending->fiscalYear->label,
                    $pending->id,
                );
            }
        }

        foreach ($grants as $grant) {
            if ($grant->position->cents !== 0) {
                $items[] = $grant->position->isNegative()
                    ? new BalanceItem(BalanceSection::GrantsUnspent, $grant->label(), Money::zero()->minus($grant->position), id: $grant->grantId)
                    : new BalanceItem(BalanceSection::GrantsReceivable, $grant->label(), $grant->position, id: $grant->grantId);
            }
        }

        return $items;
    }

    /**
     * @param  array<string, TreasuryCategoryModel>  $categories
     * @return list<CategoryResult>
     */
    private function results(YearFigures $figures, array $categories): array
    {
        $results = [];

        foreach ($figures->byCategory() as $categoryId => [$book, $adjustments]) {
            $category = $categories[$categoryId];
            $type = CategoryType::from($category->type);
            $results[] = new CategoryResult($categoryId, $category->name, $type, ModelLine::from((string) $category->model_line), $this->told($type, $book), $this->told($type, $adjustments));
        }

        usort($results, static fn (CategoryResult $one, CategoryResult $other): int => $one->position() <=> $other->position());

        return $results;
    }

    /**
     * The result against the version in force of the budget of the year
     *
     * @param  array<string, TreasuryCategoryModel>  $categories
     */
    private function budgetOf(FiscalYear $year, IncomeStatement $result, array $categories): BudgetOutcome
    {
        $actual = [];

        foreach ($result->categories as $category) {
            $actual[$category->categoryId] = $category->total();
        }

        return $this->outcome($this->budgets->currentOf(BudgetOwner::fiscalYear($year->id)), $actual, $actual, $categories);
    }

    /**
     * Every activity there has been anything of until then: what earlier accounts said of it, and
     * what the year adds
     *
     * @param  array<string, TreasuryCategoryModel>  $categories
     * @return list<ActivityOutcome>
     */
    private function activities(YearFigures $figures, ?AnnualAccounts $before, array $categories): array
    {
        $until = [];
        $inYear = [];

        foreach ($before->activities ?? [] as $activity) {
            $inYear[$activity->activityId] = [];

            foreach ($activity->outcome->categories as $category) {
                $until[$activity->activityId][$category->categoryId] = $category->actual;
            }
        }

        foreach ($figures->byActivity() as $activityId => $ofActivity) {
            foreach ($ofActivity as $categoryId => $cents) {
                $amount = $this->told(CategoryType::from($categories[$categoryId]->type), $cents);
                $inYear[$activityId][$categoryId] = $amount;
                $until[$activityId][$categoryId] = ($until[$activityId][$categoryId] ?? Money::zero())->plus($amount);
            }
        }

        $outcomes = [];

        foreach (TreasuryActivityModel::query()->whereKey(array_keys($inYear))->orderBy('name')->orderBy('id')->get(['id', 'name']) as $activity) {
            $outcomes[] = new ActivityOutcome($activity->id, $activity->name, $this->outcome($this->budgets->currentOf(BudgetOwner::activity($activity->id)), $inYear[$activity->id], $until[$activity->id] ?? [], $categories));
        }

        return $outcomes;
    }

    /**
     * @param  array<string, Money>  $inYear  by category
     * @param  array<string, Money>  $actual  by category
     * @param  array<string, TreasuryCategoryModel>  $categories
     */
    private function outcome(?Budget $budget, array $inYear, array $actual, array $categories): BudgetOutcome
    {
        $planned = $budget->lines ?? [];
        $lines = [];

        foreach (array_keys([...$planned, ...$actual]) as $categoryId) {
            $category = $categories[$categoryId];
            $lines[] = new PlannedCategory(
                $categoryId,
                $planned[$categoryId]->categoryName ?? $category->name,
                CategoryType::from($category->type),
                ModelLine::from((string) $category->model_line),
                $planned[$categoryId]->amount ?? null,
                $inYear[$categoryId] ?? Money::zero(),
                $actual[$categoryId] ?? Money::zero(),
            );
        }

        usort($lines, static fn (PlannedCategory $one, PlannedCategory $other): int => $one->position() <=> $other->position());

        return new BudgetOutcome($budget?->version, $budget?->assemblyOn, $budget?->minutes, $lines);
    }

    /**
     * The accounts that had to be checked on the last day, and what was found
     *
     * @return list<CheckedBalance>
     */
    private function checkedBalances(DateTimeImmutable $day): array
    {
        $balances = $this->balances->accounts($day);
        $real = [];

        // Of several of one day, the last one counts
        foreach (TreasuryBalanceCheckModel::query()->whereDate('checked_on', $day->format('Y-m-d'))->orderBy('id')->get() as $check) {
            $real[$check->account_id] = Money::fromCents($check->real_cents);
        }

        $unchecked = array_map(static fn ($account): string => $account->id, $this->checks->uncheckedOn($day));
        $checked = [];

        foreach (TreasuryAccountModel::query()->whereKey([...array_keys($real), ...$unchecked])->orderBy('sort')->orderBy('id')->get(['id', 'name']) as $account) {
            $checked[] = new CheckedBalance($account->id, $account->name, $balances[$account->id], $real[$account->id] ?? null);
        }

        return $checked;
    }

    /**
     * What came in in the category of the grants, shared to any or not, and what that one counts for
     */
    private function publicFunding(FiscalYear $year, IncomeStatement $result): PublicFunding
    {
        $grants = TreasuryCategoryModel::query()->where('reserved', ReservedCategory::Grants->value)->value('id');
        $income = static fn (): Builder => TreasuryEntryModel::query()->where('fiscal_year_id', $year->id)->where('kind', EntryKind::Income->value);
        $ofGrants = array_filter($result->categories, static fn (CategoryResult $category): bool => $category->categoryId === $grants);

        return new PublicFunding(
            received: Money::fromCents((int) $income()->where('category_id', $grants)->sum('effect_cents')),
            collected: Money::fromCents((int) $income()->sum('effect_cents')),
            imputed: Money::sum(array_values(array_map(static fn (CategoryResult $category): Money => $category->total(), $ofGrants))),
            income: $result->total(CategoryType::Income),
        );
    }

    /**
     * What is spent is told above zero
     */
    private function told(CategoryType $type, int $cents): Money
    {
        return Money::fromCents($type === CategoryType::Expense ? -$cents : $cents);
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function cents(mixed $sum): int
    {
        return is_numeric($sum) ? (int) $sum : 0;
    }
}
