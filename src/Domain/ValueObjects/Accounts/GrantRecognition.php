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
     * @param  Money  $receivedInAll  until now, later years included
     * @param  Money  $repaidInAll  until now, later years included
     * @param  Money  $earnedBefore  what the accounts of the year before said was earned
     */
    public function __construct(
        private Money $granted,
        private bool $isGrantedByThen,
        private bool $isClosed,
        private Money $received,
        private Money $spent,
        private Money $repaid,
        private Money $repaidInYear,
        private Money $receivedInAll,
        private Money $repaidInAll,
        private Money $earnedBefore,
    ) {}

    /**
     * All it has been income of, less what was given back
     */
    public function earned(): Money
    {
        $most = match (true) {
            $this->isClosed => $this->receivedInAll->minus($this->repaidInAll),
            $this->isGrantedByThen => $this->granted->minus($this->repaid),
            // Nobody owes it yet; what came in was granted, whatever its day says
            default => Money::fromCents(min($this->granted->cents, $this->received->cents))->minus($this->repaid),
        };

        return Money::fromCents(max(0, min($this->spent->cents, $most->cents)));
    }

    /**
     * What it is income of in the year; below zero when less was granted after all
     */
    public function income(): Money
    {
        return $this->earned()->minus($this->earnedBefore)->plus($this->repaidCost());
    }

    /**
     * What was given back in the year and had been income of another one: only that is a cost. The
     * rest was owed already.
     */
    public function repaidCost(): Money
    {
        $lost = $this->earnedBefore->minus($this->earned())->cents;

        return Money::fromCents(max(0, min($lost, $this->repaidInYear->cents)));
    }

    /**
     * Above zero, what is to be collected; below, what is owed
     */
    public function position(): Money
    {
        return $this->earned()->minus($this->received->minus($this->repaid));
    }
}
