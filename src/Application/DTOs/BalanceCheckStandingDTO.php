<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * How one check stands against the ledger as it is now
 */
final readonly class BalanceCheckStandingDTO
{
    /**
     * @param  Money  $book  what the ledger says now of the end of that day
     * @param  Money  $difference  what there was over it; below zero when there was less
     * @param  bool  $counts  only the last one made of a day does
     */
    public function __construct(
        public Money $book,
        public Money $difference,
        public bool $counts,
    ) {}
}
