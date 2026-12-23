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

    public function save(Entry $entry): void;

    /**
     * Its vouchers go first
     */
    public function delete(string $id): void;

    /**
     * What its reversals add up to
     *
     * @param  string|null  $exceptId  a reversal left out of the sum
     */
    public function reversedOf(string $id, ?string $exceptId = null): Money;

    public function anyInYear(string $fiscalYearId): bool;

    /**
     * Whether any entry comes from the account or goes to it
     */
    public function anyInAccount(string $accountId): bool;

    public function anyInCategory(string $categoryId): bool;

    public function anyInActivity(string $activityId): bool;
}
