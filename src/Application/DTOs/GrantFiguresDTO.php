<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the ledger says of a grant, in one fiscal year or until now. Of one year alone any of them
 * may be below zero: what was undone is counted in the year that undoes it.
 */
final readonly class GrantFiguresDTO
{
    public Money $collected;

    public Money $receivedBefore;

    public Money $spentBefore;

    /**
     * @param  Money|null  $granted  as the grant says now; none while it is not granted
     * @param  Money  $received  $collected and $receivedBefore included
     * @param  Money  $spent  $spentBefore included
     * @param  Money|null  $collected  what settled something the opening had to be collected of it: money the first year started with already
     * @param  Money|null  $receivedBefore  what had come in before the first fiscal year
     * @param  Money|null  $spentBefore  what had been spent before it
     */
    public function __construct(
        public ?Money $granted,
        public Money $received,
        public Money $spent,
        public Money $repaid,
        ?Money $collected = null,
        ?Money $receivedBefore = null,
        ?Money $spentBefore = null,
    ) {
        $this->collected = $collected ?? Money::zero();
        $this->receivedBefore = $receivedBefore ?? Money::zero();
        $this->spentBefore = $spentBefore ?? Money::zero();
    }

    /**
     * What is still to come in; null while it is not granted
     */
    public function pending(): ?Money
    {
        return $this->granted instanceof Money ? $this->atLeastNothing($this->granted->minus($this->received)) : null;
    }

    /**
     * What came in and has been neither spent nor given back; below zero when it was spent before it
     * came in
     */
    public function balance(): Money
    {
        return $this->received->minus($this->spent)->minus($this->repaid);
    }

    /**
     * «Remanente»: what is left over of what came in
     */
    public function left(): Money
    {
        return $this->atLeastNothing($this->balance());
    }

    private function atLeastNothing(Money $amount): Money
    {
        return $amount->isNegative() ? Money::zero() : $amount;
    }
}
