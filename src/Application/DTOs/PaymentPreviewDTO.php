<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What following a source would enter in the ledger now
 */
final readonly class PaymentPreviewDTO
{
    /**
     * @param  array<string, array{count: int, total: Money}>  $accounts  what goes to each account, by its id
     * @param  int  $waiting  those that would wait
     * @param  int  $rejected  those that cannot be read
     * @param  bool  $isWhole  false when there are more than are counted at once
     */
    public function __construct(
        public DateTimeImmutable $since,
        public int $count,
        public Money $total,
        public array $accounts,
        public int $waiting,
        public int $rejected,
        public bool $isWhole,
    ) {}
}
