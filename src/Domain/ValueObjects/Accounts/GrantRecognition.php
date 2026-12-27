<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What a grant counts as in the accounts of a year (accounting plan for small non-profit entities,
 * rule 20): it is earned as what it pays for is spent. What came in and is not earned is owed, and
 * what is earned and has not come in is to be collected, up to what was granted by the end of the
 * year. Amounts are those until that day unless they say otherwise.
 */
final readonly class GrantRecognition
{
    /**
     * @param  bool  $isGrantedByThen  whether it was decided by the last day of the year
     * @param  bool  $isClosed  nothing else is expected of it: it is what came in, whenever that was
     * @param  Money  $spent  what is still to be paid and is of it included
     * @param  Money  $received  all that came in, over what was granted too, with $already whole
     * @param  Money  $receivedInAll  until now, later years included, and without what was lost: what really came in
     * @param  Money  $repaidInAll  until now, later years included
     * @param  Money  $earnedBefore  what it had been income of when the year started; what the opening counted, for the first one
     * @param  Money  $already  what of $received the opening of the first year counted: in its accounts or still to be collected, so it is in
     *                          the social fund and never income again
     * @param  Money  $lost  what of $already never came in: given up, or settled for less. The ledger and what was given up say its cost
     */
    public function __construct(
        private Money $granted,
        private bool $isGrantedByThen,
        private bool $isClosed,
        private Money $received,
        private Money $spent,
        private Money $repaid,
        private Money $receivedInYear,
        private Money $repaidInYear,
        private Money $receivedInAll,
        private Money $repaidInAll,
        private Money $earnedBefore,
        private Money $already,
        private Money $lost,
    ) {}

    /**
     * All it has been income of, less what was given back. What was lost had been, so it stays here:
     * its cost is told apart.
     */
    public function earned(): Money
    {
        return $this->position()->plus($this->received)->minus($this->repaid);
    }

    /**
     * What it is income of in the year; below zero when less was granted after all
     */
    public function income(): Money
    {
        return $this->earned()->minus($this->earnedBefore)->plus($this->repaidCost());
    }

    /**
     * What was given back in the year and had been income of another one: only that is a cost. What
     * was owed when it started is given back first.
     */
    public function repaidCost(): Money
    {
        $lost = $this->earnedBefore->minus($this->earned())->cents;

        $repaidBefore = $this->repaid->minus($this->repaidInYear);
        $owed = $this->received->minus($this->receivedInYear)->minus($repaidBefore)->minus($this->earnedBefore);

        return Money::fromCents(max(0, min($lost, $this->repaidInYear->cents - max(0, $owed->cents))));
    }

    /**
     * Above zero, what is to be collected; below, what is owed
     */
    public function position(): Money
    {
        $left = $this->due()->minus($this->kept());

        return $left->isPositive() ? Money::fromCents(max(0, $left->cents - $this->stillLost()->cents)) : $left;
    }

    /**
     * What it pays for of what was spent. What came in over what was granted was never earned: giving
     * that back takes nothing away. What the opening counted is earned though it was not spent, while
     * it is not given back nor lost, nor less was granted after all.
     */
    private function due(): Money
    {
        $most = match (true) {
            $this->isClosed => $this->receivedInAll->minus($this->repaidInAll),
            $this->isGrantedByThen => $this->upToGranted(Money::fromCents(max($this->granted->cents, $this->came()->cents))),
            // Nobody owes it yet; what came in was granted, whatever its day says
            default => $this->upToGranted($this->came()),
        };

        $ofTheOpening = min($this->already->minus($this->lost)->cents, $this->kept()->cents, $this->isClosed ? PHP_INT_MAX : $this->granted->cents);

        return Money::fromCents(max(0, min($this->spent->cents, $most->cents), $ofTheOpening));
    }

    /**
     * What came in, or is still pending as the opening left it
     */
    private function came(): Money
    {
        return $this->received->minus($this->lost);
    }

    private function kept(): Money
    {
        return $this->came()->minus($this->repaid);
    }

    /**
     * What was lost is never to be collected again because something else is spent. Only what is still
     * to come of what was granted may be it: once more than the rest comes in, it was not lost after all.
     */
    private function stillLost(): Money
    {
        return $this->isClosed ? Money::zero() : Money::fromCents(min($this->lost->cents, max(0, $this->granted->minus($this->came())->cents)));
    }

    private function upToGranted(Money $amount): Money
    {
        return Money::fromCents(min($this->granted->cents, $amount->minus($this->repaid)->cents));
    }
}
