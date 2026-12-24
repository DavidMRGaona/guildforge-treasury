<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use App\Application\Spreadsheets\DTOs\SpreadsheetLimitsDTO;
use App\Application\Spreadsheets\Enums\SpreadsheetFormat;
use App\Application\Spreadsheets\Services\SpreadsheetRowReaderInterface;
use App\Domain\Spreadsheets\Exceptions\SpreadsheetReadException;
use App\Domain\Spreadsheets\SpreadsheetReadFailure;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Domain\Enums\StatementFormat;

/**
 * A file of the bank, read: a Norma 43 one or a sheet, told by what it holds
 */
final readonly class OpenedStatement
{
    /** Rows a sheet may have beside its movements: what is above and below its table */
    private const int ROWS_AROUND = 200;

    private function __construct(
        public StatementFormat $format,
        public ?Norma43File $norma43,
        public ?SheetStatement $sheet,
    ) {}

    /**
     * @throws SpreadsheetReadException when it is too large or no sheet that can be read
     */
    public static function at(string $path, SpreadsheetRowReaderInterface $sheets): self
    {
        $size = is_file($path) ? filesize($path) : false;

        // The reader of sheets says the rest
        if ($size !== false && $size <= StatementImportServiceInterface::MAX_BYTES) {
            $contents = (string) file_get_contents($path);

            if (Norma43File::isOne($contents)) {
                return new self(StatementFormat::Norma43, Norma43File::read($contents), null);
            }
        }

        $limits = new SpreadsheetLimitsDTO(maxRows: StatementImportServiceInterface::MAX_LINES + self::ROWS_AROUND, maxBytes: StatementImportServiceInterface::MAX_BYTES);

        try {
            $sheet = $sheets->rows($path, $limits);
        } catch (SpreadsheetReadException $exception) {
            // Said as people count: in movements
            throw $exception->reason === SpreadsheetReadFailure::TooManyRows
                ? new SpreadsheetReadException(SpreadsheetReadFailure::TooManyRows, limit: StatementImportServiceInterface::MAX_LINES)
                : $exception;
        }

        return new self($sheet->format === SpreadsheetFormat::Xlsx ? StatementFormat::Xlsx : StatementFormat::Csv, null, new SheetStatement($sheet));
    }
}
