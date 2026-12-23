<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;

interface BudgetRepositoryInterface
{
    /**
     * Every version, the newest first
     *
     * @return list<Budget>
     */
    public function of(BudgetOwner $owner): array;

    /**
     * The one being prepared
     */
    public function draftOf(BudgetOwner $owner): ?Budget;

    /**
     * The one in force: the last one approved or fixed
     */
    public function currentOf(BudgetOwner $owner): ?Budget;

    public function anyOf(BudgetOwner $owner): bool;

    public function anyWithCategory(string $categoryId): bool;

    /**
     * @param  string|null  $decidedBy  who approved or fixed it, only when that is what is saved
     */
    public function save(Budget $budget, ?string $decidedBy = null): void;

    public function delete(string $id): void;
}
