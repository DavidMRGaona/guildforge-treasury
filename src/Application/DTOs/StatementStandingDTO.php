<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * The last balance the bank gave of an account beside the ledger as it is now
 */
final readonly class StatementStandingDTO
{
    /**
     * @param  Money  $bank  the final balance of the last statement
     * @param  Money  $book  what the ledger says at the end of that day
     * @param  int  $pending  lines until that day nobody has dealt with
     * @param  Money  $pendingSum  what they still have to bring to the ledger
     */
    public function __construct(
        public string $accountId,
        public DateTimeImmutable $from,
        public DateTimeImmutable $on,
        public Money $bank,
        public Money $book,
        public int $pending,
        public Money $pendingSum,
    ) {}

    /**
     * Above zero when the bank has more than the ledger
     */
    public function difference(): Money
    {
        return $this->bank->minus($this->book);
    }

    /**
     * Whether dealing with the lines that wait is all there is to do
     */
    public function isExplained(): bool
    {
        return $this->difference()->cents === $this->pendingSum->cents;
    }
}
