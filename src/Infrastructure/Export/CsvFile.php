<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Export;

use App\Application\Spreadsheets\FormulaGuard;
use DateTimeInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use RuntimeException;

/**
 * A sheet as CSV for spreadsheets in Spanish: UTF-8 with BOM, so accents read right, and ";" as
 * separator. Amounts have a decimal comma and no thousands separator and days are dd/mm/yyyy, so
 * they are read as what they are; only texts are guarded, never an amount below zero.
 */
final readonly class CsvFile
{
    private const string SEPARATOR = ';';

    /**
     * @throws RuntimeException when no temporary stream can be opened
     */
    public function bytes(ExportSheet $sheet): string
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new RuntimeException('No temporary stream for the export');
        }

        try {
            fwrite($stream, "\u{FEFF}");

            if ($sheet->headers !== []) {
                $this->write($stream, $sheet->headers);
            }
            foreach ($sheet->rows as $row) {
                $this->write($stream, $row);
            }
            foreach ($sheet->totals as $row) {
                $this->write($stream, $row);
            }

            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream
     * @param  list<string|int|Money|DateTimeInterface|null>  $row
     */
    private function write($stream, array $row): void
    {
        fputcsv($stream, array_map(static fn (string|int|Money|DateTimeInterface|null $value): string => match (true) {
            $value === null => '',
            is_string($value) => FormulaGuard::neutraliseInCsv($value),
            is_int($value) => (string) $value,
            $value instanceof Money => $value->format(',', ''),
            default => $value->format('d/m/Y'),
        }, $row), self::SEPARATOR, escape: '');
    }
}
