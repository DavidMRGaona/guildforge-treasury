<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Something the ledger leaves below zero that cannot be: a cash box, or what is left of a loan or
 * a deposit. A sign that an entry is missing or wrong; never a reason to refuse one.
 */
final readonly class ShortfallDTO
{
    /**
     * @param  string  $id  of the account or the category
     * @param  Money  $amount  below zero
     * @param  DateTimeImmutable|null  $since  the first day of the years not approved a cash box
     *                                         ends below zero, with that day's balance; null for a
     *                                         category
     */
    public function __construct(
        public string $id,
        public string $name,
        public Money $amount,
        public ?DateTimeImmutable $since,
    ) {}
}
