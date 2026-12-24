<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Statements;

use Modules\Treasury\Domain\ValueObjects\KnownStatementLine;
use Modules\Treasury\Domain\ValueObjects\StatementComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatementComparisonTest extends TestCase
{
    /**
     * Each line as «day cents text balance»; what is expected, as its standing and the one it is or may be
     *
     * @return iterable<string, array{list<string>, list<string>, list<string>}>
     */
    public static function files(): iterable
    {
        yield 'nothing before' => [['1 30 CUOTA -'], [], ['new']];
        yield 'two fees of one day are two' => [['1 30 CUOTA -', '1 30 CUOTA -'], [], ['new', 'new']];
        yield 'the same file again' => [['1 30 CUOTA -', '1 30 CUOTA -'], ['1 30 CUOTA -', '1 30 CUOTA -'], ['known a', 'known b']];
        yield 'one more than there was' => [['1 30 CUOTA -', '1 30 CUOTA -'], ['1 30 CUOTA -'], ['known a', 'new']];
        yield 'another day, amount or way' => [['2 30 CUOTA -', '1 31 CUOTA -', '1 -30 CUOTA -'], ['1 30 CUOTA -'], ['new', 'new', 'new']];
        yield 'the balance tells which one is new' => [['1 30 CUOTA 130', '1 30 CUOTA 160'], ['1 30 CUOTA 160'], ['new', 'known a']];
        yield 'the rest of a day cut in two may be the same one' => [['1 30 CUOTA 160'], ['1 30 CUOTA 130'], ['doubtful a']];
        yield 'one file says the balance and the other does not' => [['1 30 CUOTA 160'], ['1 30 CUOTA -'], ['known a']];
        yield 'told in another way' => [['1 30 TRANSFERENCIA -'], ['1 30 TRANSF. -'], ['doubtful a']];
        yield 'another one of the same amount, with the first one there' => [['1 30 CUOTA -', '1 30 BIZUM -'], ['1 30 CUOTA -'], ['known a', 'new']];
        yield 'the exact one goes first, whatever the order' => [['1 30 BIZUM -', '1 30 CUOTA -'], ['1 30 CUOTA -'], ['new', 'known a']];
        yield 'each one accounts for a single line' => [['1 30 X -', '1 30 Y -', '1 30 Z -'], ['1 30 CUOTA -', '1 30 LUZ -'], ['doubtful a', 'doubtful b', 'new']];
    }

    /**
     * @param  list<string>  $file
     * @param  list<string>  $known
     * @param  list<string>  $expected
     */
    #[DataProvider('files')]
    public function test_nothing_is_lost_nor_counted_twice(array $file, array $known, array $expected): void
    {
        $compared = StatementComparison::of($this->lines($file), $this->lines($known));

        $this->assertSame($expected, array_map(static fn (array $line): string => trim($line['standing']->value.' '.$line['id']), $compared));
    }

    /**
     * @param  list<string>  $lines
     * @return list<KnownStatementLine>
     */
    private function lines(array $lines): array
    {
        return array_map(static function (string $line, int $index): KnownStatementLine {
            [$day, $cents, $text, $balance] = explode(' ', $line);

            return new KnownStatementLine(chr(ord('a') + $index), '2026-03-0'.$day, (int) $cents, $text, $balance === '-' ? null : (int) $balance);
        }, $lines, array_keys($lines));
    }
}
