<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use DateTimeImmutable;

/**
 * A movement as the statement of the bank says it
 */
final readonly class StatementMove
{
    /**
     * @param  int  $row  where it is in the file
     * @param  DateTimeImmutable  $on  the day the bank entered it in the account
     * @param  DateTimeImmutable|null  $valueOn  the one it counts from for interests
     * @param  Money  $amount  below zero when money went out
     * @param  string  $text  already clean (StatementText)
     * @param  Money|null  $balance  what was left after it
     */
    public function __construct(
        public int $row,
        public DateTimeImmutable $on,
        public ?DateTimeImmutable $valueOn,
        public Money $amount,
        public string $text,
        public ?Money $balance,
    ) {}
}
