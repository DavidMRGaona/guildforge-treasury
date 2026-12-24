<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Export\CsvFile;
use Modules\Treasury\Infrastructure\Export\ExportSheet;
use PHPUnit\Framework\TestCase;

final class CsvFileTest extends TestCase
{
    public function test_a_spreadsheet_in_spanish_reads_its_amounts_and_days(): void
    {
        $bytes = (new CsvFile)->bytes(new ExportSheet('Libro', ['Fecha', 'Concepto', 'Importe'], [
            [new DateTimeImmutable('2026-03-01'), 'Papelería', Money::fromCents(-123_450)],
            [null, 'Con; dentro', Money::fromCents(5)],
        ], [['Total', 2, null]]));

        $this->assertSame("\u{FEFF}Fecha;Concepto;Importe\n01/03/2026;Papelería;-1234,50\n;\"Con; dentro\";0,05\nTotal;2;\n", $bytes);
    }

    public function test_a_text_is_never_run_and_an_amount_below_zero_stays_a_number(): void
    {
        $bytes = (new CsvFile)->bytes(new ExportSheet('Libro', ['=1+1'], [['=1+1'], ['+34 600'], ['-5'], ['@SUM(A1)'], ["\tx"], ["\rx"], [Money::fromCents(-500)]]));

        $this->assertSame("\u{FEFF}'=1+1\n'=1+1\n\"'+34 600\"\n'-5\n'@SUM(A1)\n\"'\tx\"\n\"'\rx\"\n-5,00\n", $bytes);
    }

    /**
     * Whoever opens it may split it by commas: what follows one is the start of a cell there
     */
    public function test_nothing_runs_however_the_file_is_split(): void
    {
        $texts = ['x,=1+1' => "x,'=1+1", 'x;=1+1' => "x;'=1+1", "x\n@SUM(A1)" => "x\n'@SUM(A1)", 'x,"=1+1"' => 'x,"\'=1+1"', 'Luz, -5 €' => 'Luz, -5 €', 'Luz, - enero' => 'Luz, - enero', 'x, +2+cmd|calc!A0' => "x, '+2+cmd|calc!A0", ' -SUM(A1)' => " '-SUM(A1)", ' +1,5+HYPERLINK("x")' => ' \'+1,5+HYPERLINK("x")', ' -1;5+cmd|calc!A0' => " '-1;5+cmd|calc!A0", ' +"a,b"&HYPERLINK("x")' => ' \'+"a,b"&HYPERLINK("x")', " +1\n+cmd|calc!A0" => " '+1\n'+cmd|calc!A0", 'a-b, c+d' => 'a-b, c+d', 'x; =1+1' => "x; '=1+1", ' @SUM(A1)' => " '@SUM(A1)", 'x, "=1"' => 'x, "\'=1"'];
        $bytes = (new CsvFile)->bytes(new ExportSheet('Libro', [], array_map(static fn (string $text): array => ['01/03/2026', $text], array_keys($texts))));
        $stream = fopen('php://temp', 'w+b') ?: $this->fail();
        fwrite($stream, substr($bytes, 3));
        rewind($stream);

        foreach ($texts as $guarded) {
            $this->assertSame(['01/03/2026', $guarded], fgetcsv($stream, separator: ';', escape: ''));
        }

        foreach (preg_split('/[,;\n]/', $bytes) ?: [] as $cell) {
            $this->assertDoesNotMatchRegularExpression('/^(?:"*[=+\-@]|[ "]*[=@]|[ "]*[+\-].*[(|!=])/', $cell);
        }
    }

    public function test_rows_are_read_one_by_one(): void
    {
        $rows = (static function () {
            yield ['Uno'];
            yield ['Dos'];
        })();

        $this->assertSame("\u{FEFF}Concepto\nUno\nDos\n", (new CsvFile)->bytes(new ExportSheet('Libro', ['Concepto'], $rows)));
    }
}
