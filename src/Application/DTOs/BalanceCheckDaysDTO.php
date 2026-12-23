<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;

/**
 * The days a balance may be checked on, both included: every one between them has its fiscal year
 */
final readonly class BalanceCheckDaysDTO
{
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {}
}
