<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\ShortfallDTO;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the ledger adds up to: what the first year opened with and every entry since. Never stored.
 */
interface TreasuryBalancesInterface
{
    /**
     * What each account holds, by id
     *
     * @param  DateTimeImmutable|null  $at  at the end of that day; null with every entry
     * @return array<string, Money>
     */
    public function accounts(?DateTimeImmutable $at = null): array;

    /**
     * What each account held at the end of the days asked of it: as accounts() for every one, asking
     * the database the same however many accounts and days they are
     *
     * @param  array<string, list<DateTimeImmutable>>  $days  by account id, in any order, repeated or not
     * @return array<string, array<string, Money>> by account id, and then by day, as Y-m-d
     */
    public function onDays(array $days): array;

    /**
     * What is left of each loan, deposit and money held for others, by category id
     *
     * @param  DateTimeImmutable|null  $at  at the end of that day; null with every entry
     * @return array<string, Money>
     */
    public function equity(?DateTimeImmutable $at = null): array;

    /**
     * The cash boxes some day ends below zero, and the loans and deposits with less than nothing
     * left. Money held for others is left out: it may be handed over before it is collected. The
     * days of an approved year are not told: nothing can be done about them.
     *
     * @param  DateTimeImmutable|null  $until  the last day that is looked at; null for every one
     * @return list<ShortfallDTO>
     */
    public function shortfalls(?DateTimeImmutable $until = null): array;
}
