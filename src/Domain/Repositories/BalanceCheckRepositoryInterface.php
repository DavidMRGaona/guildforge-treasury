<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\BalanceCheck;

interface BalanceCheckRepositoryInterface
{
    public function find(string $id): ?BalanceCheck;

    public function add(BalanceCheck $check): void;

    public function delete(string $id): void;

    public function anyOfAccount(string $accountId): bool;

    public function anyInYear(string $fiscalYearId): bool;
}
