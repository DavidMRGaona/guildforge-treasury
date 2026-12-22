<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the checks of an account add up to, against the ledger as it is now
 */
final readonly class AccountChecksDTO
{
    /**
     * @param  DateTimeImmutable|null  $squaredOn  the last day checked with no difference
     * @param  DateTimeImmutable|null  $offOn  the last day checked, when it has a difference: always
     *                                          after the other one
     * @param  Money|null  $offBy  that difference: what there was over the ledger
     */
    public function __construct(
        public ?DateTimeImmutable $squaredOn,
        public ?DateTimeImmutable $offOn,
        public ?Money $offBy,
    ) {}
}
