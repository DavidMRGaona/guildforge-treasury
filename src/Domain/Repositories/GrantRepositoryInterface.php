<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\Grant;

interface GrantRepositoryInterface
{
    public function find(string $id): ?Grant;

    /**
     * Every one somebody gave, also justified and closed, by the day it was granted
     *
     * @return list<Grant>
     */
    public function awarded(): array;

    /**
     * Those with something said of before the first fiscal year, what the opening had to be collected included
     *
     * @return list<Grant>
     */
    public function withBefore(): array;

    /**
     * What each one is called, by id
     *
     * @return array<string, string>
     */
    public function names(): array;

    public function save(Grant $grant): void;

    public function delete(string $id): void;

    public function anyOfActivity(string $activityId): bool;

    /**
     * Whether something is still expected of any grant of the activity
     */
    public function anyOpenOfActivity(string $activityId): bool;

    /**
     * Whether money of the ledger is shared to it
     */
    public function hasShares(string $id): bool;

    /**
     * Whether a year already approved counts on it: with money shared to it, something pending of it, or
     * what there was before
     */
    public function countsInApprovedYear(string $id): bool;
}
