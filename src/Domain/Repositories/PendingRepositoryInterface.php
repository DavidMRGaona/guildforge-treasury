<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Entities\WriteOff;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What is pending, of the opening and of every closing, and what was given up of it. Those of the
 * opening are written with it (OpeningRepositoryInterface).
 */
interface PendingRepositoryInterface
{
    public function find(string $id): ?PendingItem;

    /**
     * As find(), keeping others from settling it until the transaction ends
     */
    public function lock(string $id): ?PendingItem;

    /**
     * What each says it is, by id
     *
     * @return array<string, string>
     */
    public function names(): array;

    /**
     * One of a closing
     */
    public function save(PendingItem $pending): void;

    public function delete(string $id): void;

    /**
     * What entries have settled of it and what was given up, reversals taken away
     *
     * @param  string|null  $exceptEntryId  an entry left out of the sum
     */
    public function settledOf(string $id, ?string $exceptEntryId = null): Money;

    /**
     * Whether any entry names it, undone since or not, or something of it was given up
     */
    public function isUsed(string $id): bool;

    /**
     * Whether a year left something pending when it ended, or something was given up in it
     */
    public function anyInYear(string $fiscalYearId): bool;

    /**
     * Whether something pending, or given up, counts in the category
     */
    public function anyWithCategory(string $categoryId): bool;

    public function anyOfActivity(string $activityId): bool;

    /**
     * Whether a grant pays for anything pending; not what the opening had to be collected of it
     */
    public function anyPaidByGrant(string $grantId): bool;

    public function writeOff(string $id): ?WriteOff;

    public function addWriteOff(WriteOff $writeOff): void;

    public function deleteWriteOff(string $id): void;
}
