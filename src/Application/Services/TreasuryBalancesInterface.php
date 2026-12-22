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
     * What one account held at the end of each of those days: as accounts() for every one, asking
     * the database the same however many they are
     *
     * @param  list<DateTimeImmutable>  $days  in any order, repeated or not
     * @return array<string, Money> by day, as Y-m-d
     */
    public function onDays(string $accountId, array $days): array;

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
     * @return list<ShortfallDTO>
     */
    public function shortfalls(): array;
}
