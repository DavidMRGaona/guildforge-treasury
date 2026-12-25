<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\StatementCandidateDTO;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\DTOs\StatementUnmatchDTO;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;

/**
 * The lines of the bank with the entries of the ledger: an entry already there, or one written from
 * the line. Only for lines of an open fiscal year. Which year an entry already there is of says
 * nothing: a match changes no figure, and what is paid on the last day of one is seen on the first
 * of the next.
 */
interface StatementMatchServiceInterface
{
    /** Days between a line and an entry for this one to be suggested */
    public const int SUGGESTED_WITHIN = 15;

    /** And for a fee to go with it by itself, when it could be nothing else */
    public const int ALONE_WITHIN = 5;

    /** Entries offered to choose among */
    public const int OFFERED = 200;

    /** Lines dealt with at once */
    public const int AT_ONCE = 200;

    /**
     * For each line, the entries of its same amount and of a day near it, the nearest first
     *
     * @param  list<string>  $lineIds
     * @return array<string, list<StatementCandidateDTO>> by line; none for those dealt with
     */
    public function suggestions(array $lineIds): array;

    /**
     * The lines that wait with something suggested, for a filter
     *
     * @return list<string>
     */
    public function suggested(): array;

    /**
     * Every entry of its account it could go with, alone or with others: those suggested first, and
     * then by how near they are
     *
     * @return list<StatementCandidateDTO>
     *
     * @throws StatementNotFoundException
     */
    public function offered(string $lineId): array;

    /**
     * Says that some entries, together, are what the bank says
     *
     * @param  list<string>  $entryIds
     *
     * @throws StatementNotFoundException
     * @throws StatementRefusedException when they do not add up to it, one goes with another line already, its
     *                                   year is not open or somebody has dealt with it meanwhile
     */
    public function match(string $lineId, array $entryIds, ?string $actorId): void;

    /**
     * Those of the lines that go with nothing yet and have a single suggestion, which is of no other
     * of the lines that wait
     *
     * @param  list<string>  $lineIds
     * @return int how many
     */
    public function matchSuggested(array $lineIds, ?string $actorId): int;

    /**
     * The fees paid by bank transfer with a single line they can be, and that with nothing else it
     * can be. Never a line somebody has matched, though it adds up no more. Of an account, or of all.
     *
     * @return int how many
     */
    public function matchFees(?string $accountId = null): int;

    /**
     * Writes in the ledger what the bank says
     *
     * @throws EntryRefusedException as EntryServiceInterface::create()
     * @throws InvalidArgumentException as EntryServiceInterface::create()
     * @throws StatementNotFoundException
     * @throws StatementRefusedException when somebody has dealt with it meanwhile or its year is not open
     */
    public function enter(string $lineId, StatementEntryDTO $data, ?string $actorId): Entry;

    /**
     * Those that may be in the ledger already: with something suggested, or with entries that add up
     * to them no more
     *
     * @param  list<string>  $lineIds
     * @return list<string>
     */
    public function inDoubt(array $lineIds): array;

    /**
     * As enter(), the same for several: all of them or none. Those inDoubt() are left as they are, to
     * be looked at one by one. They settle nothing pending: what is left of it changes with each one,
     * and nobody would have been told.
     *
     * @param  list<string>  $lineIds
     * @return int how many
     *
     * @throws EntryRefusedException
     * @throws InvalidArgumentException
     * @throws StatementNotFoundException
     * @throws StatementRefusedException also when some are money in and some money out
     */
    public function enterMany(array $lineIds, StatementEntryDTO $data, ?string $actorId): int;

    /**
     * What was said of the last line that said the same and still has its text, when it was written
     * in the ledger: what can still be used, and never who paid or was paid
     *
     * @phpstan-impure
     *
     * @throws StatementNotFoundException
     */
    public function lastTime(string $lineId): ?StatementEntryDTO;

    /**
     * What undoing it takes away
     *
     * @throws StatementNotFoundException
     */
    public function undoing(string $lineId): StatementUnmatchDTO;

    /**
     * The line waits again; the entry written from it, if any, is deleted
     *
     * @param  string  $read  the fingerprint of what undoing() told
     *
     * @throws EntryRefusedException when the entry cannot be deleted
     * @throws StatementNotFoundException
     * @throws StatementRefusedException when something has changed since, or its year is not open
     */
    public function undo(string $lineId, string $read, ?string $actorId): void;
}
