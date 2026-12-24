<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Statements;

use Modules\Treasury\Infrastructure\Statements\SheetCells;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SheetCellsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function amounts(): iterable
    {
        foreach ([
            '30,00' => 3_000, '-30,00' => -3_000, '+30,00' => 3_000, '1.234,56' => 123_456, '-1.234,56 €' => -123_456, '30' => 3_000, '30,5' => 3_050,
            // As an .xlsx gives its numbers
            '1234.5' => 123_450, '-0.07' => -7,
            // Thousands: an amount never has three decimals
            '1.234' => 123_400,
            // As in English
            '1,234.56' => 123_456, '-12,345,678.90' => -1_234_567_890,
            '30,00-' => -3_000, '(30,00)' => -3_000, "\u{2212}30,00" => -3_000, '- 30,00 EUR' => -3_000, 'EUR 30,00' => 3_000, "1\u{A0}234,56" => 123_456, '0,00' => 0,
            '' => null, 'treinta' => null, '1,234' => null, '1.23.4' => null, '30,00 USD' => null, '--3' => null, '(-3,00)' => null, '1.234,567' => null, '01/03/2026' => null,
        ] as $written => $cents) {
            yield '«'.$written.'»' => [(string) $written, $cents];
        }
    }

    #[DataProvider('amounts')]
    public function test_it_reads_amounts_as_banks_write_them(string $written, ?int $cents): void
    {
        $this->assertSame($cents, SheetCells::amount($written)?->cents);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function days(): iterable
    {
        foreach ([
            '2026-03-01' => '2026-03-01', '2026-03-01 18:30:00' => '2026-03-01', '01/03/2026' => '2026-03-01', '1/3/2026' => '2026-03-01', '01-03-2026' => '2026-03-01',
            '01.03.2026' => '2026-03-01', '01/03/26' => '2026-03-01', '01/03/2026 18:30' => '2026-03-01', '20260301' => '2026-03-01',
            // The day always goes first: never the month
            '03/13/2026' => null, '31/02/2026' => null, '' => null, 'marzo' => null, '46082' => null, '01/03' => null, '01/03-2026' => null,
        ] as $written => $day) {
            yield '«'.$written.'»' => [(string) $written, $day];
        }
    }

    #[DataProvider('days')]
    public function test_it_reads_days_as_banks_write_them(string $written, ?string $day): void
    {
        $this->assertSame($day, SheetCells::day($written)?->format('Y-m-d'));
    }
}
