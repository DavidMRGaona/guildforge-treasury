<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\ValueObjects\Money;

interface EntryRepositoryInterface
{
    public function find(string $id): ?Entry;

    /**
     * As find(), keeping others from changing it until the transaction ends
     */
    public function lock(string $id): ?Entry;

    /**
     * Whether who paid or was paid, its notes and its vouchers went at the end of their period
     */
    public function isForgotten(string $id): bool;

    public function save(Entry $entry): void;

    /**
     * With what is shared of it; its vouchers go first
     */
    public function delete(string $id): void;

    /**
     * What its reversals add up to
     *
     * @param  string|null  $exceptId  a reversal left out of the sum
     */
    public function reversedOf(string $id, ?string $exceptId = null): Money;

    /**
     * What its reversals leave pending again of what it settled
     *
     * @param  string|null  $exceptId  a reversal left out of the sum
     */
    public function undoneSettledOf(string $id, ?string $exceptId = null): Money;

    /**
     * What its reversals undo of what is shared to each grant
     *
     * @param  string|null  $exceptId  a reversal left out of the sums
     * @return array<string, int> cents, by grant
     */
    public function undoneSharesOf(string $id, ?string $exceptId = null): array;

    /**
     * The entry in force of a payment of another module, the one no reversal undoes, as lock()
     */
    public function lockOfPayment(string $paymentId): ?Entry;

    /**
     * Those of a year that follow a payment of another module, reversals apart, as lock()
     *
     * @return list<Entry>
     */
    public function lockAutomaticIn(string $fiscalYearId): array;

    /**
     * How many of them there are
     */
    public function countAutomaticIn(string $fiscalYearId): int;

    /**
     * Whether a year has something else than those
     */
    public function anyWrittenIn(string $fiscalYearId): bool;

    /**
     * Whether any entry comes from the account or goes to it
     */
    public function anyInAccount(string $accountId): bool;

    public function anyInCategory(string $categoryId): bool;

    public function anyInActivity(string $activityId): bool;
}
