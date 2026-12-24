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
     * Whether one of an account starts before a day and goes on until it, or past it
     */
    public function anyAcross(string $accountId, DateTimeImmutable $day): bool;

    /**
     * The days of its lines, each once
     *
     * @return list<DateTimeImmutable>
     */
    public function daysOf(string $importId): array;

    /**
     * What is done with its lines, to tell whether it has changed
     */
    public function stateOf(string $importId): string;

    /**
     * Those of other imports discarded for being repeated in one of this
     *
     * @return list<string>
     */
    public function repeatedIn(string $importId): array;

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

    /**
     * Those there are, always locked in the same order, so two people with the same ones never wait for
     * each other
     *
     * @param  list<string>  $ids
     * @return list<StatementLine>
     */
    public function lockLines(array $ids): array;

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
