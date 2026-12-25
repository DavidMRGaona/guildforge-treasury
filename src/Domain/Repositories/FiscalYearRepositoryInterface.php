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
     * In order
     *
     * @return list<FiscalYear>
     */
    public function all(): array;

    /**
     * The one that day is in; null when it is in none
     */
    public function containing(DateTimeImmutable $day): ?FiscalYear;

    /**
     * The first of those that take entries
     */
    public function oldestOpen(): ?FiscalYear;

    /**
     * Those that take entries, the oldest first
     *
     * @return list<FiscalYear>
     */
    public function open(): array;

    /**
     * Whether some year before that position is not approved yet
     */
    public function anyEarlierNotApproved(int $position): bool;

    public function add(FiscalYear $year): void;

    /**
     * Stores its status, and whether what was closed is still true
     */
    public function saveStatus(FiscalYear $year): void;

    /**
     * The figures of a closed year have changed since; nothing for any other
     */
    public function outdate(string $id): void;

    public function delete(string $id): void;
}
