<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use App\Domain\Spreadsheets\Exceptions\SpreadsheetReadException;
use Modules\Treasury\Application\DTOs\StatementFileDTO;
use Modules\Treasury\Application\DTOs\StatementOutlineDTO;
use Modules\Treasury\Application\DTOs\StatementPreviewDTO;
use Modules\Treasury\Application\DTOs\StatementUndoDTO;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;

/**
 * The statements of the bank: a file (Norma 43, .xlsx or .csv) whose movements wait beside the
 * ledger, where none counts. The file is only read: whoever uploaded it deletes it.
 */
interface StatementImportServiceInterface
{
    public const int MAX_LINES = 5000;

    public const int MAX_BYTES = 5 * 1024 * 1024;

    /**
     * Why an account takes no statement, if it does not
     *
     * @throws AccountNotFoundException
     */
    public function refusal(string $accountId): ?StatementRefusal;

    /**
     * What a file is and what has to be said of it before it is imported
     *
     * @throws AccountNotFoundException
     * @throws SpreadsheetReadException
     * @throws StatementRefusedException when it is of another account of the treasury
     * @throws StatementUnreadableException
     */
    public function outline(StatementFileDTO $file): StatementOutlineDTO;

    /**
     * What a row of a sheet would propose, chosen as the header of its table; null when it says nothing
     *
     * @throws AccountNotFoundException
     * @throws SpreadsheetReadException
     * @throws StatementRefusedException
     * @throws StatementUnreadableException
     */
    public function proposal(StatementFileDTO $file, int $headerRow): ?StatementColumns;

    /**
     * What importing it would do now
     *
     * @throws AccountNotFoundException
     * @throws SpreadsheetReadException
     * @throws StatementRefusedException
     * @throws StatementUnreadableException
     */
    public function preview(StatementFileDTO $file): StatementPreviewDTO;

    /**
     * Imports it as it is beside what there is now, and remembers its columns
     *
     * @throws AccountNotFoundException
     * @throws SpreadsheetReadException
     * @throws StatementRefusedException when nothing of it is new, or for refusal()
     * @throws StatementUnreadableException
     */
    public function import(StatementFileDTO $file, ?string $actorId): StatementPreviewDTO;

    /**
     * What undoing one takes away
     *
     * @throws StatementNotFoundException
     */
    public function undoing(string $importId): StatementUndoDTO;

    /**
     * Takes all of it away, or nothing
     *
     * @param  string  $read  the fingerprint of what undoing() told
     *
     * @throws StatementNotFoundException
     * @throws StatementRefusedException when something of it has changed since
     */
    public function undo(string $importId, string $read, ?string $actorId): void;
}
