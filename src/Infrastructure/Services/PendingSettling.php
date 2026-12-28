<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SettledPending;

/**
 * How much of something pending an entry settles, written by hand or by the payment it follows. The
 * pending is locked before it is looked at, always after the entry: two entries of the same one,
 * which share the lock of the treasury, wait for each other and never settle more than there is.
 */
final readonly class PendingSettling
{
    public function __construct(
        private PendingRepositoryInterface $pendings,
        private EntryRepositoryInterface $entries,
        private FiscalYearRepositoryInterface $years,
    ) {}

    /**
     * What somebody writes: all that is left when it is settled whole or paid with as much, and what
     * the entry is worth otherwise. Asked again whenever the entry is saved, so what the form says
     * beforehand is what is stored
     *
     * @param  bool  $isWhole  «con esto queda saldado»
     * @param  GrantShareList  $grants  how the entry is shared: what was left of a grant is settled only by what is of it
     * @param  Entry|null  $before  how the entry was, which does not count against itself
     *
     * @throws EntryRefusedException
     */
    public function settle(string $pendingId, bool $isWhole, EntryKind $kind, Money $amount, GrantShareList $grants, FiscalYear $year, ?Entry $before): SettledPending
    {
        if (! $grants->maySettle()) {
            throw EntryRefusedException::because(EntryRefusal::SettlesAndShares);
        }

        $pending = $this->pendings->lock($pendingId);

        if (! $pending instanceof PendingItem || $pending->direction->settledBy() !== $kind) {
            throw EntryRefusedException::because(EntryRefusal::PendingUnavailable);
        }

        if ($grants->repaid()->isPositive() && ! $pending->isLeftOfAGrant()) {
            throw EntryRefusedException::because(EntryRefusal::RepaysNotItsOwn);
        }

        $worth = $pending->worthOf($amount, $grants);

        if (! $worth->isPositive()) {
            throw EntryRefusedException::because(EntryRefusal::SettlesOfGrant);
        }

        if (! $this->isAfter($year, $pending)) {
            throw EntryRefusedException::because(EntryRefusal::PendingNotYet);
        }

        $left = $this->leftOf($pending, $before?->id);

        if (! $left->isPositive()) {
            throw EntryRefusedException::because(EntryRefusal::PendingSettled);
        }

        return new SettledPending($pendingId, SettledPending::amountOf($worth, $left, $isWhole));
    }

    /**
     * Before several entries are changed at once: all they settle, after all of them and always in the same
     * order, so nobody waits for somebody who waits for them
     *
     * @param  list<Entry>  $entries  locked already
     */
    public function lockWhatIsSettledBy(array $entries): void
    {
        $ids = array_unique(array_filter(array_map(static fn (Entry $entry): ?string => $entry->settles?->pendingId, $entries)));
        sort($ids);
        array_map($this->pendings->lock(...), $ids);
    }

    /**
     * What an entry settles once more of it is shared to a grant: the same, unless what it settles was left of
     * a grant, which only what is of that one does
     *
     * @throws EntryRefusedException
     */
    public function sharedAs(Entry $entry, GrantShareList $grants, FiscalYear $year): ?SettledPending
    {
        $pending = $entry->settles instanceof SettledPending ? $this->pendings->lock($entry->settles->pendingId) : null;

        return $entry->settles instanceof SettledPending && $pending?->isLeftOfAGrant() === true
            ? $this->settle($pending->id, $pending->isSettledWholeBy($entry), $entry->kind, $entry->amount, $grants, $year, $entry)
            : $entry->settles;
    }

    /**
     * What an entry that follows its source settles once it is of another amount or year: nothing
     * when that year cannot, or nothing is left
     *
     * @param  Entry  $like  the one that says what it settled, itself or the one it takes the place of
     * @param  string|null  $exceptId  the entry that does not count against itself, when it is stored
     */
    public function following(Entry $like, Money $amount, FiscalYear $year, ?string $exceptId): ?SettledPending
    {
        if (! $like->settles instanceof SettledPending) {
            return null;
        }

        // As much as it was: it settles what it did, whatever became of the rest since
        $isAsItWas = $like->id === $exceptId && $like->amount->cents === $amount->cents;
        $settles = $this->again($like->settles->pendingId, $like->settlesForLess(), $like->kind, $amount, $year, $exceptId);

        return $isAsItWas && $settles instanceof SettledPending ? $like->settles : $settles;
    }

    /**
     * What a payment settles once it is entered again, as its entry did before it left the ledger.
     * Nothing used the pending meanwhile, so it may say the opposite by now
     *
     * @param  string|null  $exceptId  the entry that does not count against itself, when it is stored
     */
    public function again(string $pendingId, bool $isWhole, EntryKind $kind, Money $amount, FiscalYear $year, ?string $exceptId = null): ?SettledPending
    {
        $pending = $this->pendings->lock($pendingId);

        if (! $pending instanceof PendingItem || $pending->direction->settledBy() !== $kind || ! $this->isAfter($year, $pending)) {
            return null;
        }

        $left = $this->leftOf($pending, $exceptId);

        return $left->isPositive() ? new SettledPending($pendingId, SettledPending::amountOf($amount, $left, $isWhole)) : null;
    }

    /**
     * What undoing a part of an entry leaves pending again: what it settled comes first, and the
     * reversal that undoes the last of it takes all that is left. Of money left of a grant it is the
     * other way round (SettledPending::undoneOf()).
     *
     * @param  GrantShareList  $grants  what is undone of each grant
     * @param  Entry|null  $stored  the reversal as it is, when it is stored already
     *
     * @throws EntryRefusedException when what it settles again by undoing less was settled otherwise since
     */
    public function undone(Entry $original, Money $amount, GrantShareList $grants, ?Entry $stored = null): ?SettledPending
    {
        if (! $original->settles instanceof SettledPending) {
            return null;
        }

        // Told otherwise and nothing else: it undoes what it did, whatever other reversals did since
        if ($stored?->amount->cents === $amount->cents && $stored->grants->state() === $grants->state()) {
            return $stored->settles;
        }

        $reversalId = $stored?->id;

        $pending = $this->pendings->lock($original->settles->pendingId);
        $settledLeft = $original->settles->amount->minus($this->entries->undoneSettledOf($original->id, $reversalId));
        $left = $original->amount->minus($this->entries->reversedOf($original->id, $reversalId));
        $share = $pending?->isLeftOfAGrant() === true ? $original->grants->byGrant()[(string) $pending->grantId] ?? null : null;
        $undone = match (true) {
            $amount->cents >= $left->cents => $settledLeft,
            $share instanceof GrantShare => SettledPending::undoneOf(
                $settledLeft,
                $share->amount->minus(Money::fromCents($this->entries->undoneSharesOf($original->id, $reversalId)[$share->grantId] ?? 0)),
                $grants->byGrant()[$share->grantId]->amount ?? Money::zero(),
            ),
            default => Money::fromCents(min($amount->cents, $settledLeft->cents)),
        };

        // Without this reversal the original settles it all again
        if ($reversalId !== null && $pending instanceof PendingItem && $this->leftOf($pending, $reversalId)->plus($undone)->isNegative()) {
            throw EntryRefusedException::because(EntryRefusal::PendingSettled);
        }

        return $undone->isPositive() ? new SettledPending($original->settles->pendingId, $undone) : null;
    }

    /**
     * Whether a reversal can go: what it left pending again may have been settled otherwise since
     */
    public function mayBeSettledAgain(Entry $reversal): bool
    {
        $pending = $reversal->settles instanceof SettledPending ? $this->pendings->lock($reversal->settles->pendingId) : null;

        return ! $pending instanceof PendingItem || ! $this->leftOf($pending, $reversal->id)->isNegative();
    }

    /**
     * What a year leaves pending is settled in another one after it
     */
    private function isAfter(FiscalYear $year, PendingItem $pending): bool
    {
        return $pending->origin === PendingOrigin::Opening || $year->position > ($this->years->find($pending->fiscalYearId)->position ?? PHP_INT_MAX);
    }

    private function leftOf(PendingItem $pending, ?string $exceptEntryId): Money
    {
        return $pending->amount->minus($this->pendings->settledOf($pending->id, $exceptEntryId));
    }
}
