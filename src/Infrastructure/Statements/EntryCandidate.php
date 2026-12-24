<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use DateTimeImmutable;

/**
 * An entry no line of an account goes with yet, seen from that account
 */
final readonly class EntryCandidate
{
    /**
     * @param  int  $cents  what it does to the account
     * @param  bool  $isTransferredFee  whether it follows a payment received by bank transfer
     */
    public function __construct(
        public string $entryId,
        public string $accountId,
        public int $cents,
        public DateTimeImmutable $on,
        public string $concept,
        public bool $isTransferredFee,
    ) {}

    public function daysFrom(DateTimeImmutable $day): int
    {
        return (int) $this->on->diff($day)->days;
    }
}
