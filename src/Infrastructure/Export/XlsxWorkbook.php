<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Export;

use App\Application\Spreadsheets\FormulaGuard;
use DateTimeInterface;
use ErrorException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Modules\Treasury\Domain\ValueObjects\Money;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;

/**
 * Sheets as an Excel workbook, through openspout, which the core already installs. Every text is a
 * text cell and guarded (Cell::fromValue() would make a formula of one starting with "="); amounts
 * are numbers with two decimals, days are dates and what is missing is blank.
 */
final readonly class XlsxWorkbook
{
    private const string AMOUNT_FORMAT = '#,##0.00';

    private const string DATE_FORMAT = 'dd/mm/yyyy';

    private const float FIRST_WIDTH = 42.0;

    private const float WIDTH = 22.0;

    private const string FILE = 'export.xlsx';

    private const string FOLDER = 'treasury-export-';

    /** What XML cannot hold, however it is escaped */
    private const string NOT_IN_XML = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u';

    /** Longer than any export takes: a folder older than this is of one that was cut short */
    private const int LEFT_AFTER_SECONDS = 3600;

    /**
     * @param  string|null  $temporaryRoot  the temporary folder of the system by default
     */
    public function __construct(private ?string $temporaryRoot = null) {}

    /**
     * @param  non-empty-list<ExportSheet>  $sheets
     * @param  string  $title  which document it is, for its properties: never who made it
     *
     * @throws RuntimeException when it cannot be written
     */
    public function bytes(array $sheets, string $title): string
    {
        // All of it in a folder of its own: what is written has names in it, and openspout leaves its
        // parts behind when it cannot put them together
        $root = ($this->temporaryRoot ?? sys_get_temp_dir()).DIRECTORY_SEPARATOR;
        $folder = $root.self::FOLDER.bin2hex(random_bytes(12));
        $this->forgetThoseCutShort($root);

        if (! mkdir($folder, 0700)) {
            throw new RuntimeException('No temporary folder for the export');
        }

        try {
            $this->write($folder, $sheets, $title);
            $bytes = file_get_contents($folder.DIRECTORY_SEPARATOR.self::FILE);
        } catch (OpenSpoutException $exception) {
            throw new RuntimeException('The export could not be written', $exception->getCode(), previous: $exception);
        } finally {
            (new Filesystem)->deleteDirectory($folder);
        }

        return $bytes === false || $bytes === '' ? throw new RuntimeException('The export was not written') : $bytes;
    }

    /**
     * One killed, or out of memory or time, never got to delete its folder. Not being able to is no
     * reason to do without this one.
     */
    private function forgetThoseCutShort(string $root): void
    {
        $files = new Filesystem;

        foreach (glob($root.self::FOLDER.'*', GLOB_ONLYDIR | GLOB_NOSORT) ?: [] as $folder) {
            try {
                // What a link leads to is of somebody else
                if (! is_link($folder) && filemtime($folder) < time() - self::LEFT_AFTER_SECONDS) {
                    $files->deleteDirectory($folder);
                }
            } catch (ErrorException|RuntimeException) {
                // Another export got there first, or it is of another user of the machine
            }
        }
    }

    /**
     * @param  non-empty-list<ExportSheet>  $sheets
     */
    private function write(string $folder, array $sheets, string $title): void
    {
        $options = new Options;
        $options->setTempFolder($folder);
        // The ones left out would go with the name of openspout, which escapes the title itself
        $options->setProperties(new Properties(title: $this->oneLine($title), application: null, creator: null, lastModifiedBy: null));
        $writer = new Writer($options);
        $writer->openToFile($folder.DIRECTORY_SEPARATOR.self::FILE);

        try {
            foreach ($sheets as $index => $sheet) {
                $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $this->writeSheet($writer, $sheet);
            }
        } finally {
            // Also after a failure, or its files stay open
            $writer->close();
        }
    }

    private function oneLine(string $text): string
    {
        return Str::squish((string) preg_replace(self::NOT_IN_XML, '', mb_scrub($text)));
    }

    private function writeSheet(Writer $writer, ExportSheet $sheet): void
    {
        // Widths go before the rows, so only those of a sheet without headers are looked at first
        $rows = $sheet->headers === [] ? [...$sheet->rows] : $sheet->rows;
        $columns = max([count($sheet->headers), ...array_map(count(...), [...is_array($rows) ? $rows : [], ...$sheet->totals])]);
        $current = $writer->getCurrentSheet();
        $current->setName($sheet->name);
        for ($column = 1; $column <= $columns; $column++) {
            $current->setColumnWidth($column === 1 ? self::FIRST_WIDTH : self::WIDTH, $column);
        }

        if ($sheet->headers !== []) {
            // The headers stay in view while scrolling
            $current->setSheetView((new SheetView)->setFreezeRow(2));
            $writer->addRow($this->row($sheet->headers, true));
        }
        foreach ($rows as $row) {
            $writer->addRow($this->row($row, false));
        }
        foreach ($sheet->totals as $row) {
            $writer->addRow($this->row($row, true));
        }
    }

    /**
     * @param  list<string|int|Money|DateTimeInterface|null>  $values
     */
    private function row(array $values, bool $isBold): Row
    {
        $style = static fn (): Style => $isBold ? (new Style)->setFontBold() : new Style;

        return new Row(array_map(static fn (string|int|Money|DateTimeInterface|null $value): Cell => match (true) {
            $value === null => new EmptyCell(null, null),
            is_string($value) => new StringCell(FormulaGuard::neutralise($value), $style()->setShouldWrapText()),
            is_int($value) => new NumericCell($value, $style()),
            $value instanceof Money => new NumericCell($value->cents / 100, $style()->setFormat(self::AMOUNT_FORMAT)),
            default => new DateTimeCell($value, $style()->setFormat(self::DATE_FORMAT)),
        }, $values));
    }
}
