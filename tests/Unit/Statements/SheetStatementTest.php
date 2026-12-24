<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit\Statements;

use App\Application\Spreadsheets\DTOs\SpreadsheetCellsDTO;
use App\Application\Spreadsheets\DTOs\SpreadsheetCellsRowDTO;
use App\Application\Spreadsheets\Enums\SpreadsheetFormat;
use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\StatementColumn;
use Modules\Treasury\Domain\Enums\StatementNotice;
use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Statement;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Domain\ValueObjects\StatementMove;
use Modules\Treasury\Infrastructure\Statements\SheetStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SheetStatementTest extends TestCase
{
    private const array ABOVE = [['Movimientos de la cuenta'], ['Titular', 'Asociación de ejemplo'], ['Saldo', '117,50']];

    public function test_it_proposes_the_columns_of_the_table_wherever_it_starts(): void
    {
        $sheet = $this->sheet([...self::ABOVE, ['F. Operación', 'Fecha valor', 'Concepto', 'Observaciones', 'Importe (EUR)', 'Saldo (€)'], ['01/03/2026', '01/03/2026', 'Cuota', '', '30,00', '130,00']]);

        $columns = $sheet->proposal();
        $this->assertInstanceOf(StatementColumns::class, $columns);
        $this->assertSame([
            'day' => ['F. Operación'], 'value_day' => ['Fecha valor'], 'text' => ['Concepto', 'Observaciones'], 'amount' => ['Importe (EUR)'], 'balance' => ['Saldo (€)'],
        ], $columns->toArray());
        $this->assertSame(4, $sheet->headerRowOf($columns));
    }

    public function test_it_proposes_a_charge_and_a_credit_apart(): void
    {
        $this->assertSame(
            ['day' => ['Fecha'], 'text' => ['Descripción'], 'charge' => ['Cargos'], 'credit' => ['Abonos']],
            $this->sheet([['Fecha', 'Descripción', 'Cargos', 'Abonos'], ['01/03/2026', 'Luz', '20', '']])->proposal()?->toArray(),
        );
    }

    public function test_it_proposes_nothing_when_no_row_looks_like_a_header(): void
    {
        $this->assertNotInstanceOf(StatementColumns::class, $this->sheet([['A', 'B'], ['01/03/2026', '30,00']])->proposal());
    }

    public function test_the_columns_are_found_by_their_text_wherever_the_bank_puts_them(): void
    {
        $columns = $this->columns();
        $sheet = $this->sheet([['Aviso'], ['SALDO', 'concepto', 'Nueva', ' Importe ', 'Fecha'], ['130,00', 'Cuota', 'x', '30,00', '01/03/2026']]);

        $this->assertSame(2, $sheet->headerRowOf($columns));
        $this->assertSame([['2026-03-01', 3_000, 'Cuota', 13_000]], $this->told($sheet->read($columns)));
    }

    public function test_it_never_guesses_when_the_bank_changes_them(): void
    {
        $sheet = $this->sheet([['Fecha', 'Concepto', 'Cantidad', 'Saldo'], ['01/03/2026', 'Cuota', '30,00', '130,00']]);

        $this->assertNull($sheet->headerRowOf($this->columns()));
        $this->assertProblem(StatementProblem::Columns, null, null, fn () => $sheet->read($this->columns()));
    }

    public function test_movements_come_oldest_first_whatever_the_order_of_the_bank(): void
    {
        $header = ['Fecha', 'Concepto', 'Importe', 'Saldo'];
        $moves = [['01/03/2026', 'Cuota', '30,00', '130,00'], ['01/03/2026', 'Luz', '-20,00', '110,00'], ['02/03/2026', 'Agua', '-10,00', '100,00']];
        $expected = [['2026-03-01', 3_000, 'Cuota', 13_000], ['2026-03-01', -2_000, 'Luz', 11_000], ['2026-03-02', -1_000, 'Agua', 10_000]];

        foreach ([$moves, array_reverse($moves)] as $rows) {
            $statement = $this->sheet([$header, ...$rows])->read($this->columns());

            $this->assertSame($expected, $this->told($statement));
            $this->assertSame([10_000, 10_000, []], [$statement->opening?->cents, $statement->closing?->cents, $statement->notices]);
            $this->assertSame(['2026-03-01', '2026-03-02'], [$statement->from->format('Y-m-d'), $statement->to->format('Y-m-d')]);
        }
    }

    public function test_the_order_within_a_single_day_comes_from_the_balances(): void
    {
        $statement = $this->sheet([['Fecha', 'Concepto', 'Importe', 'Saldo'], ['01/03/2026', 'Luz', '-20,00', '110,00'], ['01/03/2026', 'Cuota', '30,00', '130,00']])->read($this->columns());

        $this->assertSame(['Cuota', 'Luz'], array_column($this->told($statement), 2));
        $this->assertSame([10_000, 11_000], [$statement->opening?->cents, $statement->closing?->cents]);
    }

    public function test_balances_that_do_not_follow_are_told_and_not_trusted(): void
    {
        $statement = $this->sheet([['Fecha', 'Concepto', 'Importe', 'Saldo'], ['01/03/2026', 'Cuota', '30,00', '130,00'], ['02/03/2026', 'Luz', '-20,00', '150,00']])->read($this->columns());

        $this->assertSame([StatementNotice::Balances], $statement->notices);
        $this->assertNotInstanceOf(Money::class, $statement->closing);
        $this->assertNotInstanceOf(Money::class, $statement->opening);
    }

    public function test_charges_are_out_and_credits_in_whatever_their_sign(): void
    {
        $columns = StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto'], 'charge' => ['Cargo'], 'credit' => ['Abono']]);
        $statement = $this->sheet([['Fecha', 'Concepto', 'Cargo', 'Abono'], ['01/03/2026', 'Luz', '20,00', ''], ['02/03/2026', 'Agua', '-10,00', '0,00'], ['03/03/2026', 'Cuota', '', '30,00']])->read($columns);

        $this->assertSame([-2_000, -1_000, 3_000], array_column($this->told($statement), 1));
        $this->assertNotInstanceOf(Money::class, $statement->closing);
        $this->assertSame([], $statement->notices);
    }

    public function test_the_texts_of_several_columns_go_together_once_each(): void
    {
        $columns = StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto', 'Detalle'], 'amount' => ['Importe']]);
        $statement = $this->sheet([['Fecha', 'Concepto', 'Detalle', 'Importe'], ['01/03/2026', 'Bizum', 'Cena', '30'], ['02/03/2026', 'Luz', 'Luz', '-3'], ['03/03/2026', '', '', '1']])->read($columns);

        $this->assertSame(['Bizum Cena', 'Luz', ''], array_column($this->told($statement), 2));
    }

    public function test_what_is_below_the_table_is_passed_over_and_counted(): void
    {
        $statement = $this->sheet([['Fecha', 'Concepto', 'Importe', 'Saldo'], ['01/03/2026', 'Cuota', '30,00', '130,00'], ['', 'Total', '30,00', ''], ['Documento sin validez']])->read($this->columns());

        $this->assertCount(1, $statement->moves);
        $this->assertSame([3, 4], $statement->passedOver);
    }

    public function test_a_movement_is_never_the_header(): void
    {
        $sheet = $this->sheet([['Fecha', 'Concepto', 'Importe', 'Saldo'], ['01/03/2026', 'ANA PEREZ', '30,00', '130,00'], ['02/03/2026', 'LUZ', '-20,00', '110,00']]);

        $this->assertSame([1], $sheet->headerCandidates());
        $forged = StatementColumns::fromArray(['day' => ['01/03/2026'], 'text' => ['ANA PEREZ'], 'amount' => ['30,00']]);
        $this->assertProblem(StatementProblem::Columns, null, null, fn () => $sheet->read($forged));
    }

    public function test_movements_above_the_header_are_told(): void
    {
        $table = [['Fecha', 'Concepto', 'Importe', 'Saldo'], ['02/03/2026', 'LUZ', '-20,00', '110,00']];

        $this->assertSame([StatementNotice::Above], $this->sheet([['01/03/2026', 'CUOTA', '30,00', '130,00'], ...$table])->read($this->columns())->notices);
        $this->assertSame([], $this->sheet([['Extracto del', '02/03/2026', '1'], ...$table])->read($this->columns())->notices);
    }

    public function test_what_moves_nothing_is_no_movement(): void
    {
        $statement = $this->sheet([['Fecha', 'Concepto', 'Importe', 'Saldo'], ['01/03/2026', 'Aviso', '0,00', '100,00'], ['02/03/2026', 'Cuota', '30,00', '130,00']])->read($this->columns());

        $this->assertSame(['Cuota'], array_column($this->told($statement), 2));
        $this->assertSame([], $statement->notices);
    }

    /**
     * @return iterable<string, array{list<list<string>>, StatementProblem, int|null, StatementColumn|null}>
     */
    public static function broken(): iterable
    {
        $last = ['31/03/2026', 'Luz', '-1,00', '1,00'];

        yield 'a day that is none' => [[['32/03/2026', 'Cuota', '30,00', '1,00'], $last], StatementProblem::Day, 2, StatementColumn::Day];
        yield 'no day among movements' => [[$last, ['', 'Cuota', '30,00', '1,00'], $last], StatementProblem::Day, 3, StatementColumn::Day];
        yield 'an amount that is none' => [[['01/03/2026', 'Cuota', 'treinta', '1,00'], $last], StatementProblem::Amount, 2, StatementColumn::Amount];
        yield 'no amount' => [[$last, ['01/03/2026', 'Cuota', '', '1,00']], StatementProblem::Amount, 3, StatementColumn::Amount];
        yield 'a balance that is none' => [[['01/03/2026', 'Cuota', '30,00', 'mucho']], StatementProblem::Amount, 2, StatementColumn::Balance];
        yield 'no movement' => [[['', 'Total', '', '']], StatementProblem::Empty, null, null];
    }

    /**
     * @param  list<list<string>>  $rows
     */
    #[DataProvider('broken')]
    public function test_one_row_wrong_refuses_the_whole_and_says_which(array $rows, StatementProblem $problem, ?int $row, ?StatementColumn $column): void
    {
        $this->assertProblem($problem, $row, $column, fn () => $this->sheet([['Fecha', 'Concepto', 'Importe', 'Saldo'], ...$rows])->read($this->columns()));
    }

    public function test_a_charge_and_a_credit_at_once_are_no_movement(): void
    {
        $columns = StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto'], 'charge' => ['Cargo'], 'credit' => ['Abono']]);

        $this->assertProblem(StatementProblem::Amount, 2, StatementColumn::Charge, fn () => $this->sheet([['Fecha', 'Concepto', 'Cargo', 'Abono'], ['01/03/2026', 'x', '1', '2']])->read($columns));
    }

    public function test_two_columns_with_the_same_text_are_told_apart(): void
    {
        $sheet = $this->sheet([['Fecha', 'Concepto', 'Importe', 'Divisa', 'Importe'], ['01/03/2026', 'Cuota', '30,00', 'EUR', '130,00']]);

        $this->assertSame(['Fecha', 'Concepto', 'Importe', 'Divisa', 'Importe (2)'], $sheet->headersIn(1));
        $columns = StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto'], 'amount' => ['Importe'], 'balance' => ['Importe (2)']]);
        $this->assertSame([['2026-03-01', 3_000, 'Cuota', 13_000]], $this->told($sheet->read($columns)));
    }

    public function test_columns_need_a_day_and_one_way_to_tell_the_amount(): void
    {
        foreach ([
            ['text' => ['a'], 'amount' => ['b']],
            ['day' => ['a']],
            ['day' => ['a'], 'charge' => ['b']],
            ['day' => ['a'], 'amount' => ['b'], 'charge' => ['c'], 'credit' => ['d']],
            ['day' => ['a'], 'amount' => ['a']],
            ['day' => ['a'], 'amount' => ['b'], 'text' => ['c', 'd', 'e', 'f']],
            ['day' => ['a', 'b'], 'amount' => ['c']],
        ] as $columns) {
            try {
                StatementColumns::fromArray($columns);
                $this->fail('Accepted '.json_encode($columns));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function columns(): StatementColumns
    {
        return StatementColumns::fromArray(['day' => ['Fecha'], 'text' => ['Concepto'], 'amount' => ['Importe'], 'balance' => ['Saldo']]);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function sheet(array $rows): SheetStatement
    {
        $cells = [];

        foreach ($rows as $index => $row) {
            $cells[] = new SpreadsheetCellsRowDTO($index + 1, $row === [] ? [''] : $row);
        }

        return new SheetStatement(new SpreadsheetCellsDTO(SpreadsheetFormat::Csv, $cells === [] ? throw new \LogicException : $cells));
    }

    /**
     * @return list<array{string, int, string, int|null}>
     */
    private function told(Statement $statement): array
    {
        return array_map(static fn (StatementMove $move): array => [$move->on->format('Y-m-d'), $move->amount->cents, $move->text, $move->balance?->cents], $statement->moves);
    }

    /**
     * @param  callable(): mixed  $read
     */
    private function assertProblem(StatementProblem $problem, ?int $row, ?StatementColumn $column, callable $read): void
    {
        try {
            $read();
        } catch (StatementUnreadableException $exception) {
            $this->assertSame([$problem, $row, $column], [$exception->problem, $exception->row, $exception->column]);

            return;
        }

        $this->fail('Expected '.$problem->value);
    }
}
