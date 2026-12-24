<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * How much an entry settles of something that was pending. More than the entry when it is settled
 * whole for less than what was owed, and less when it was paid with more: only the difference counts
 * in the result of its year.
 */
final readonly class SettledPending
{
    /**
     * @throws InvalidArgumentException when it is not above zero or is past the cap
     */
    public function __construct(
        public string $pendingId,
        public Money $amount,
    ) {
        if (! $amount->isPositive() || ! $amount->isWithinCap()) {
            throw new InvalidArgumentException('What is settled is above zero and up to the cap');
        }
    }

    /**
     * How much something of an amount settles of what is left: all of it when it is settled whole or
     * paid with as much, and what it is worth otherwise. The form says it beforehand and the service
     * stores it, both from here.
     *
     * @param  Money  $left  without what the entry itself settles already
     */
    public static function amountOf(Money $amount, Money $left, bool $isWhole): Money
    {
        return $isWhole || $amount->cents > $left->cents ? $left : $amount;
    }
}
