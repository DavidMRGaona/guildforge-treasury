<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What a reversal of an entry may be: up to what is left of it, on a day of the oldest open year
 */
final readonly class ReversalOptionsDTO
{
    public function __construct(
        public Money $left,
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {}
}
