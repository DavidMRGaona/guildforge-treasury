<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * What a treasury account held when the first fiscal year started
 */
final readonly class OpeningBalance
{
    /**
     * @throws InvalidArgumentException when the amount is past the cap
     */
    public function __construct(public string $accountId, public Money $amount)
    {
        if (! $amount->isWithinCap()) {
            throw new InvalidArgumentException('The balance is past the cap');
        }
    }
}
