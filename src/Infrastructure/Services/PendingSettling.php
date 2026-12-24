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
     * the entry is worth otherwise
     *
     * @param  bool  $isWhole  «con esto queda saldado»
     * @param  Entry|null  $before  how the entry was, which does not count against itself
     *
     * @throws EntryRefusedException
     */
    public function settle(string $pendingId, bool $isWhole, EntryKind $kind, Money $amount, FiscalYear $year, ?Entry $before): SettledPending
    {
        $pending = $this->pendings->lock($pendingId);

        if (! $pending instanceof PendingItem || $pending->direction->settledBy() !== $kind) {
            throw EntryRefusedException::because(EntryRefusal::PendingUnavailable);
        }

        if (! $this->isAfter($year, $pending)) {
            throw EntryRefusedException::because(EntryRefusal::PendingNotYet);
        }

        // Nothing about it was changed: neither does what it settles, whatever became of the rest since
        if ($before?->settles?->pendingId === $pendingId && $before->amount->cents === $amount->cents && $isWhole === self::isSettledWhole($before)) {
            return $before->settles;
        }

        $left = $this->leftOf($pending, $before?->id);

        if (! $left->isPositive()) {
            throw EntryRefusedException::because(EntryRefusal::PendingSettled);
        }

        return new SettledPending($pendingId, $isWhole || $amount->cents > $left->cents ? $left : $amount);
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
        $pending = $like->settles instanceof SettledPending ? $this->pendings->lock($like->settles->pendingId) : null;

        if (! $pending instanceof PendingItem || ! $this->isAfter($year, $pending)) {
            return null;
        }

        // As much as it was: it settles what it did, whatever became of the rest since
        if ($like->id === $exceptId && $like->amount->cents === $amount->cents) {
            return $like->settles;
        }

        $left = $this->leftOf($pending, $exceptId);

        return $left->isPositive()
            ? new SettledPending($pending->id, self::isSettledWhole($like) || $amount->cents > $left->cents ? $left : $amount)
            : null;
    }

    /**
     * What undoing a part of an entry leaves pending again: what it settled comes first, and the
     * reversal that undoes the last of it takes all that is left
     *
     * @param  string|null  $reversalId  the reversal, when it is stored already
     *
     * @throws EntryRefusedException when what it settles again by undoing less was settled otherwise since
     */
    public function undone(Entry $original, Money $amount, ?string $reversalId = null): ?SettledPending
    {
        if (! $original->settles instanceof SettledPending) {
            return null;
        }

        $pending = $this->pendings->lock($original->settles->pendingId);
        $settledLeft = $original->settles->amount->minus($this->entries->undoneSettledOf($original->id, $reversalId));
        $left = $original->amount->minus($this->entries->reversedOf($original->id, $reversalId));
        $undone = $amount->cents >= $left->cents ? $settledLeft : Money::fromCents(min($amount->cents, $settledLeft->cents));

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
     * Settled for less than what was owed: the difference counts, and nothing is left
     */
    public static function isSettledWhole(Entry $entry): bool
    {
        return $entry->settles instanceof SettledPending && $entry->settles->amount->cents > $entry->amount->cents;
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
