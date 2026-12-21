<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\FiscalYear;

interface FiscalYearRepositoryInterface
{
    public function find(string $id): ?FiscalYear;

    public function first(): ?FiscalYear;

    public function last(): ?FiscalYear;

    public function any(): bool;

    /**
     * Whether some year before that position is not approved yet
     */
    public function anyEarlierNotApproved(int $position): bool;

    public function add(FiscalYear $year): void;

    /**
     * Stores its status, the only thing of a year that changes
     */
    public function saveStatus(FiscalYear $year): void;

    public function delete(string $id): void;
}
