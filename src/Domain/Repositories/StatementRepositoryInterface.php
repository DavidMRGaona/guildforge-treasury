<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use DateTimeImmutable;
use Modules\Treasury\Domain\Entities\StatementImport;
use Modules\Treasury\Domain\Entities\StatementLine;
use Modules\Treasury\Domain\ValueObjects\KnownStatementLine;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Domain\ValueObjects\StatementMove;

interface StatementRepositoryInterface
{
    /**
     * Those of an account between two days, both included
     *
     * @return list<KnownStatementLine>
     */
    public function knownBetween(string $accountId, DateTimeImmutable $from, DateTimeImmutable $to): array;

    /**
     * @param  list<array{move: StatementMove, textKey: string, repeatsId: string|null}>  $lines
     */
    public function add(StatementImport $import, array $lines): void;

    /**
     * Keeping others from changing it until the transaction ends
     */
    public function lockImport(string $id): ?StatementImport;

    public function findImport(string $id): ?StatementImport;

    /**
     * The last one of an account that ends before a day and says its final balance
     */
    public function lastEndingBefore(string $accountId, DateTimeImmutable $day): ?StatementImport;

    /**
     * @return array{lines: int, discarded: int}
     */
    public function countsOf(string $importId): array;

    /**
     * The days of its lines that go with some entry
     *
     * @return list<DateTimeImmutable>
     */
    public function matchedDaysOf(string $importId): array;

    /**
     * With its lines
     */
    public function deleteImport(string $id): void;

    public function lockLine(string $id): ?StatementLine;

    public function findLine(string $id): ?StatementLine;

    /**
     * Only what is done with it
     */
    public function saveLine(StatementLine $line): void;

    public function anyOfAccount(string $accountId): bool;

    public function columnsOf(string $accountId): ?StatementColumns;

    public function saveColumns(string $accountId, StatementColumns $columns): void;
}
