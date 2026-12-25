<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\StatementCandidateDTO;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\DTOs\StatementUnmatchDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\StatementLine;
use Modules\Treasury\Domain\Entities\StatementMatch;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\StatementMatchRepositoryInterface;
use Modules\Treasury\Domain\Repositories\StatementRepositoryInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementMatchModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Infrastructure\Statements\EntryCandidate;
use Modules\Treasury\Infrastructure\Statements\EntryCandidates;

/**
 * What it takes is always taken in this order, so nobody waits for each other: the treasury, the
 * lines and then the entries, those of each by their id. What an entry settles comes last.
 */
final readonly class StatementMatchService implements StatementMatchServiceInterface
{
    public function __construct(
        private StatementRepositoryInterface $statements,
        private StatementMatchRepositoryInterface $matches,
        private EntryRepositoryInterface $entries,
        private EntryServiceInterface $ledger,
        private VoucherRepositoryInterface $vouchers,
        private FiscalYearRepositoryInterface $years,
        private ChangeLogInterface $changes,
        private StatementLineRelease $release,
        private TreasuryWriteLock $lock,
    ) {}

    public function suggestions(array $lineIds): array
    {
        $lines = TreasuryStatementLineModel::query()->whereKey($lineIds)->pending()->get();
        $candidates = EntryCandidates::of($lines, self::SUGGESTED_WITHIN);
        $suggestions = array_fill_keys($lineIds, []);

        foreach ($lines as $line) {
            $suggestions[$line->id] = array_map($this->offer(...), $candidates->near($line, self::SUGGESTED_WITHIN));
        }

        return $suggestions;
    }

    public function suggested(): array
    {
        $lines = $this->waiting(null);
        $candidates = EntryCandidates::of($lines, self::SUGGESTED_WITHIN);

        return array_values($lines
            ->filter(static fn (TreasuryStatementLineModel $line): bool => $candidates->near($line, self::SUGGESTED_WITHIN) !== [])
            ->map(static fn (TreasuryStatementLineModel $line): string => $line->id)
            ->all());
    }

    public function offered(string $lineId): array
    {
        $line = $this->statements->findLine($lineId) ?? throw StatementNotFoundException::withId($lineId);
        $written = $line->on->format('Y-m-d');
        $own = array_map(static fn (StatementMatch $match): string => $match->entryId, $this->matches->ofLine($lineId));
        $suggested = EntryCandidates::of(TreasuryStatementLineModel::query()->whereKey($lineId)->get(), self::SUGGESTED_WITHIN)->ofAll();
        $offered = [];

        // These come whatever there is nearer
        foreach ($suggested as $candidate) {
            $offered[$candidate->entryId] = $candidate;
        }

        foreach (['account_id' => 1, 'to_account_id' => -1] as $column => $sign) {
            $free = EntryCandidates::free($line->accountId, $column, $lineId);
            $free->with('payment');
            $nearest = (clone $free)->whereKey($own)->get()
                ->concat((clone $free)->whereDate('occurred_on', '<=', $written)->orderByDesc('occurred_on')->limit(self::OFFERED)->get())
                ->concat($free->whereDate('occurred_on', '>', $written)->orderBy('occurred_on')->limit(self::OFFERED)->get());

            foreach ($nearest as $entry) {
                $offered[$entry->id] ??= EntryCandidates::seenFrom($line->accountId, $entry, $sign);
            }
        }

        $isSuggested = array_fill_keys(array_map(static fn (EntryCandidate $candidate): string => $candidate->entryId, $suggested), true);
        // What it goes with already, though it adds up no more, and then what it may be
        $placeOf = static fn (EntryCandidate $candidate): array => [
            ! in_array($candidate->entryId, $own, true), ! isset($isSuggested[$candidate->entryId]), $candidate->daysFrom($line->on), $candidate->entryId,
        ];
        usort($offered, static fn (EntryCandidate $one, EntryCandidate $other): int => $placeOf($one) <=> $placeOf($other));

        return array_map($this->offer(...), array_slice($offered, 0, self::OFFERED));
    }

    public function match(string $lineId, array $entryIds, ?string $actorId): void
    {
        $this->pair($lineId, $entryIds, $actorId, ChangeAction::Matched, isChosen: true);
    }

    public function matchSuggested(array $lineIds, ?string $actorId): int
    {
        $this->refuse(count($lineIds) > self::AT_ONCE ? StatementRefusal::TooMany : null);
        $pairs = array_filter($this->onlyPairs(null), static fn (string $lineId): bool => in_array($lineId, $lineIds, true), ARRAY_FILTER_USE_KEY);

        return $this->pairAll(array_map(static fn (EntryCandidate $candidate): string => $candidate->entryId, $pairs), $actorId, ChangeAction::Matched);
    }

    public function matchFees(?string $accountId = null): int
    {
        $lines = $this->waiting($accountId)->keyBy('id');
        $fees = array_filter($this->onlyPairs($accountId), function (EntryCandidate $candidate, string $lineId) use ($lines): bool {
            $line = $lines->get($lineId);

            return $line instanceof TreasuryStatementLineModel
                && $candidate->isFeeOnItsDay
                && $candidate->daysFrom($this->dayOf($line)) <= self::ALONE_WITHIN
                // Somebody said they are not the same, or the line may be there twice
                && ! $line->is_loose
                && $line->repeats_line_id === null;
        }, ARRAY_FILTER_USE_BOTH);

        return $this->pairAll(array_map(static fn (EntryCandidate $candidate): string => $candidate->entryId, $fees), null, ChangeAction::MatchedAlone);
    }

    public function enter(string $lineId, StatementEntryDTO $data, ?string $actorId): Entry
    {
        return DB::transaction(function () use ($lineId, $data, $actorId): Entry {
            $this->lock->share();

            return $this->write($this->pending($lineId), $data, $actorId);
        });
    }

    public function enterMany(array $lineIds, StatementEntryDTO $data, ?string $actorId): int
    {
        if ($data->settlesPendingId !== null) {
            throw new InvalidArgumentException('Several lines at once settle nothing pending');
        }

        $lineIds = array_values(array_unique($lineIds));
        $this->refuse(count($lineIds) > self::AT_ONCE ? StatementRefusal::TooMany : null);

        return DB::transaction(function () use ($lineIds, $data, $actorId): int {
            $this->lock->share();
            sort($lineIds);
            $lines = array_map($this->pending(...), $lineIds);
            $ways = array_unique(array_map(static fn (StatementLine $line): bool => $line->amount->isPositive(), $lines));
            $this->refuse(count($ways) > 1 ? StatementRefusal::BothWays : null);

            $isInDoubt = array_fill_keys($this->inDoubt($lineIds), true);
            $lines = array_filter($lines, static fn (StatementLine $line): bool => ! isset($isInDoubt[$line->id]));

            foreach ($lines as $line) {
                $this->write($line, $data, $actorId);
            }

            return count($lines);
        });
    }

    public function inDoubt(array $lineIds): array
    {
        $matched = TreasuryStatementMatchModel::query()->whereIn('line_id', $lineIds)->distinct()->pluck('line_id')->all();
        $suggested = array_keys(array_filter($this->suggestions($lineIds), static fn (array $candidates): bool => $candidates !== []));

        return array_values(array_unique([...$matched, ...$suggested]));
    }

    public function lastTime(string $lineId): ?StatementEntryDTO
    {
        $line = TreasuryStatementLineModel::query()->find($lineId) ?? throw StatementNotFoundException::withId($lineId);

        // Without text every line would be the same
        if ($line->text === null) {
            return null;
        }

        $match = TreasuryStatementMatchModel::query()
            ->where('is_entered', true)
            ->whereHas('line', static fn (Builder $lines): Builder => $lines
                ->where('text_key', $line->text_key)
                // What is left of a line whose text is gone only keeps it from being imported twice
                ->whereNotNull('text')
                ->where('amount_cents', $line->amount_cents > 0 ? '>' : '<', 0))
            ->with(['entry.category', 'entry.activity', 'entry.account', 'entry.toAccount'])
            ->orderByDesc('id')
            ->first();

        return $match instanceof TreasuryStatementMatchModel ? $this->saidOf($match->entry, $match->account_id, $line->account_id) : null;
    }

    public function undoing(string $lineId): StatementUnmatchDTO
    {
        $this->statements->findLine($lineId) ?? throw StatementNotFoundException::withId($lineId);
        $matches = $this->matches->ofLine($lineId);
        $written = array_find($matches, static fn (StatementMatch $match): bool => $match->isEntered);
        $entered = $written instanceof StatementMatch ? $this->entries->find($written->entryId) : null;
        $vouchers = $entered instanceof Entry ? count($this->vouchers->of($entered->id)->vouchers) : 0;
        $isElsewhere = $entered instanceof Entry && count($this->matches->ofEntry($entered->id)) > 1;

        return new StatementUnmatchDTO($entered, count($matches) - ($entered instanceof Entry ? 1 : 0), $vouchers, $isElsewhere, hash('sha256', serialize([
            array_map(static fn (StatementMatch $match): string => $match->id, $matches), $entered?->fingerprint(), $vouchers, $isElsewhere,
        ])));
    }

    public function undo(string $lineId, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($lineId, $read, $actorId): void {
            $this->lock->share();
            $line = $this->statements->lockLine($lineId) ?? throw StatementNotFoundException::withId($lineId);

            // Before its match, which goes with it: whoever deletes the entry takes them in this order too
            foreach ($this->matches->ofLine($lineId) as $match) {
                if ($match->isEntered) {
                    $this->entries->lock($match->entryId);
                }
            }

            $undoing = $this->undoing($lineId);
            $this->refuse(hash_equals($undoing->fingerprint, $read) ? null : StatementRefusal::LineChanged);
            $this->refuse($this->isYearOpen($line->on) ? null : StatementRefusal::YearNotOpen);
            $this->release->release($line, [], $actorId);

            if ($undoing->entered instanceof Entry) {
                $this->ledger->delete($undoing->entered->id, $undoing->entered->fingerprint(), $actorId);
            }

            $line->loosen();
            $this->statements->saveLine($line);
        });
    }

    /**
     * @param  list<string>  $entryIds
     * @param  bool  $isChosen  whether somebody said these ones: nothing else undoes what somebody matched
     */
    private function pair(string $lineId, array $entryIds, ?string $actorId, ChangeAction $action, bool $isChosen): void
    {
        DB::transaction(function () use ($lineId, $entryIds, $actorId, $action, $isChosen): void {
            $this->lock->share();
            $line = $this->pending($lineId);
            $this->refuse($action === ChangeAction::MatchedAlone && ($line->isLoose || $line->isDoubtful) ? StatementRefusal::NotPending : null);
            $this->refuse(! $isChosen && $this->matches->ofLine($lineId) !== [] ? StatementRefusal::NotPending : null);
            $entryIds = array_values(array_unique($entryIds));
            sort($entryIds);
            $effects = array_map(fn (string $entryId): Money => $this->effectOf($entryId, $line), $entryIds);
            $this->refuse($effects !== [] && Money::sum($effects)->cents === $line->amount->cents ? null : StatementRefusal::OtherAmount);
            $had = $this->release->release($line, $entryIds, $actorId);

            foreach ($entryIds as $entryId) {
                $this->add($line, $entryId, isEntered: false, actorId: $actorId);

                if (! in_array($entryId, $had, true)) {
                    $this->changes->add(ChangeSubject::Entry, $entryId, $action, [$this->dayTold($line)], $actorId);
                }
            }
        });
    }

    /**
     * What an entry, which nobody changes until this ends, does to the account of a line
     */
    private function effectOf(string $entryId, StatementLine $line): Money
    {
        $entry = $this->entries->lock($entryId) ?? throw StatementRefusedException::because(StatementRefusal::EntryUnavailable);
        $effect = $entry->effectOn($line->accountId);
        $isTaken = array_any($this->matches->ofEntry($entryId), static fn (StatementMatch $match): bool => $match->accountId === $line->accountId && $match->lineId !== $line->id);
        $this->refuse($effect->cents === 0 || $isTaken ? StatementRefusal::EntryUnavailable : null);

        return $effect;
    }

    /**
     * Each on its own: one somebody has dealt with meanwhile never keeps the others from it
     *
     * @param  array<string, string>  $pairs  entry by line
     */
    private function pairAll(array $pairs, ?string $actorId, ChangeAction $action): int
    {
        $paired = 0;

        foreach ($pairs as $lineId => $entryId) {
            try {
                $this->pair($lineId, [$entryId], $actorId, $action, isChosen: false);
                $paired++;
            } catch (StatementRefusedException|StatementNotFoundException) {
                // It waits, for somebody to look at it
            }
        }

        return $paired;
    }

    private function write(StatementLine $line, StatementEntryDTO $data, ?string $actorId): Entry
    {
        $isMoneyIn = $line->amount->isPositive();
        $comesFromOther = $data->kind === EntryKind::Transfer && $isMoneyIn && $data->otherAccountId !== null;

        $entry = $this->ledger->create(new EntryDataDTO(
            kind: $data->kind,
            occurredOn: $line->on,
            accountId: $comesFromOther ? $data->otherAccountId : $line->accountId,
            amount: $isMoneyIn ? $line->amount : Money::zero()->minus($line->amount),
            concept: $data->concept ?? mb_substr((string) $line->text, 0, Entry::CONCEPT_MAX_LENGTH),
            toAccountId: $comesFromOther ? $line->accountId : $data->otherAccountId,
            categoryId: $data->categoryId,
            movement: $data->movement,
            counterparty: $data->counterparty,
            notes: $data->notes,
            activityId: $data->activityId,
            grants: $data->grants,
            settlesPendingId: $data->settlesPendingId,
            settlesWhole: $data->settlesWhole,
        ), new VoucherList, $actorId);

        // An expense of money that came in, or the other way round
        $this->refuse($entry->effectOn($line->accountId)->cents === $line->amount->cents ? null : StatementRefusal::OtherAmount);
        $this->release->release($line, [], $actorId);
        $this->add($line, $entry->id, isEntered: true, actorId: $actorId);
        $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::Matched, [$this->dayTold($line)], $actorId);

        return $entry;
    }

    /**
     * A line that waits, which nobody else deals with until this ends
     */
    private function pending(string $lineId): StatementLine
    {
        $line = $this->statements->lockLine($lineId) ?? throw StatementNotFoundException::withId($lineId);
        $this->refuse($line->isDiscarded() || $this->matches->isSettled($lineId) ? StatementRefusal::NotPending : null);
        $this->refuse($this->isYearOpen($line->on) ? null : StatementRefusal::YearNotOpen);

        return $line;
    }

    private function add(StatementLine $line, string $entryId, bool $isEntered, ?string $actorId): void
    {
        $isAdded = $this->matches->add(new StatementMatch(Str::uuid7()->toString(), $line->id, $entryId, $line->accountId, $isEntered, $actorId));
        $this->refuse($isAdded ? null : StatementRefusal::EntryUnavailable);
    }

    private function dayTold(StatementLine $line): FieldChange
    {
        return new FieldChange('statement_on', null, $line->on->format('Y-m-d'));
    }

    /**
     * The lines and the entries that may go with each other and with nothing else. Every line that
     * waits counts, so those that cannot be dealt with now keep an entry from another too.
     *
     * @return array<string, EntryCandidate> by line, those of an open year that go with nothing yet alone
     */
    private function onlyPairs(?string $accountId): array
    {
        $lines = $this->waiting($accountId);
        $candidates = EntryCandidates::of($lines, self::SUGGESTED_WITHIN);
        $open = TreasuryFiscalYearModel::query()->where('status', FiscalYearStatus::Open->value)->get();
        $isOpen = static fn (TreasuryStatementLineModel $line): bool => $open->contains(static fn (TreasuryFiscalYearModel $year): bool => $line->occurred_on->betweenIncluded($year->starts_on, $year->ends_on));
        $pairs = [];
        $asked = [];

        foreach ($lines as $line) {
            $near = $candidates->near($line, self::SUGGESTED_WITHIN);

            foreach ($near as $candidate) {
                // A transfer is seen from two accounts, and goes with a line of each
                $key = $candidate->accountId.'|'.$candidate->entryId;
                $asked[$key] = ($asked[$key] ?? 0) + 1;
            }

            if (count($near) === 1 && ! $line->getAttribute('matches_exists') && $isOpen($line)) {
                $pairs[$line->id] = $near[0];
            }
        }

        return array_filter($pairs, static fn (EntryCandidate $candidate): bool => $asked[$candidate->accountId.'|'.$candidate->entryId] === 1);
    }

    /**
     * @return Collection<int, TreasuryStatementLineModel>
     */
    private function waiting(?string $accountId): Collection
    {
        return TreasuryStatementLineModel::query()
            ->pending()
            ->when($accountId !== null, static fn (Builder $lines): Builder => $lines->where('account_id', $accountId))
            ->orderBy('id')
            ->select(['id', 'account_id', 'occurred_on', 'amount_cents', 'repeats_line_id', 'is_loose'])
            ->withExists('matches')
            ->get();
    }

    /**
     * What was said of an entry that can still be said, seen from the account of a line. Never who it
     * was: a text many payments have would name somebody else.
     */
    private function saidOf(TreasuryEntryModel $entry, string $wasAccountId, string $accountId): StatementEntryDTO
    {
        $kind = EntryKind::from($entry->kind);
        $other = $entry->account_id === $wasAccountId ? $entry->toAccount : $entry->account;

        return new StatementEntryDTO(
            kind: $kind,
            concept: $entry->concept,
            categoryId: $entry->category?->is_active === true ? $entry->category_id : null,
            movement: $entry->movement === null ? null : EquityMovement::from($entry->movement),
            otherAccountId: $kind === EntryKind::Transfer && $other?->is_active === true && $other->id !== $accountId ? $other->id : null,
            activityId: $entry->activity?->is_archived === false ? $entry->activity_id : null,
        );
    }

    private function offer(EntryCandidate $candidate): StatementCandidateDTO
    {
        return new StatementCandidateDTO($candidate->entryId, $candidate->on, $candidate->concept, Money::fromCents($candidate->cents));
    }

    private function dayOf(TreasuryStatementLineModel $line): DateTimeImmutable
    {
        return new DateTimeImmutable($line->occurred_on->format('Y-m-d'));
    }

    private function isYearOpen(DateTimeImmutable $day): bool
    {
        return $this->years->containing($day)?->status === FiscalYearStatus::Open;
    }

    private function refuse(?StatementRefusal $refusal): void
    {
        if ($refusal instanceof StatementRefusal) {
            throw StatementRefusedException::because($refusal);
        }
    }
}
