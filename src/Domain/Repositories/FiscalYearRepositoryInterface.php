<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use DateTimeImmutable;
use Modules\Treasury\Domain\Entities\FiscalYear;

interface FiscalYearRepositoryInterface
{
    public function find(string $id): ?FiscalYear;

    public function first(): ?FiscalYear;

    public function last(): ?FiscalYear;

    public function any(): bool;

    /**
     * The one that day is in; null when it is in none
     */
    public function containing(DateTimeImmutable $day): ?FiscalYear;

    /**
     * The first of those that take entries
     */
    public function oldestOpen(): ?FiscalYear;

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
