<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\StatementMatch;

interface StatementMatchRepositoryInterface
{
    /**
     * @return list<StatementMatch>
     */
    public function ofLine(string $lineId): array;

    /**
     * Those of the lines of an import
     *
     * @return list<StatementMatch>
     */
    public function ofImport(string $importId): array;

    /**
     * Those of an entry, one per account at most
     *
     * @return list<StatementMatch>
     */
    public function ofEntry(string $entryId): array;

    /**
     * @return bool false when the entry has one in that account already
     */
    public function add(StatementMatch $match): bool;

    public function deleteOfLine(string $lineId): void;

    /**
     * Whether what a line goes with adds up to it now
     */
    public function isSettled(string $lineId): bool;
}
