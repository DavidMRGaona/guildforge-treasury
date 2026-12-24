<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use App\Application\Spreadsheets\DTOs\SpreadsheetCellsDTO;
use App\Application\Spreadsheets\DTOs\SpreadsheetCellsRowDTO;
use App\Application\Spreadsheets\SpreadsheetHeader;
use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\StatementColumn;
use Modules\Treasury\Domain\Enums\StatementNotice;
use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\Iban;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Statement;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;
use Modules\Treasury\Domain\ValueObjects\StatementMove;
use Modules\Treasury\Domain\ValueObjects\StatementText;

/**
 * A bank statement in a sheet, whose table may have anything above and below it. One row that
 * cannot be read refuses the whole: a statement with a movement less squares with nothing.
 */
final readonly class SheetStatement
{
    /** Rows with text looked at to find the header of the table */
    public const int HEADER_WITHIN = 60;

    /** How banks call each column, as headerKey() leaves them; first the most likely one */
    private const array KNOWN = [
        'day' => ['fecha operacion', 'fecha de operacion', 'f. operacion', 'fecha oper.', 'fecha contable', 'f. contable', 'fecha', 'data operacio', 'data', 'date'],
        'value_day' => ['fecha valor', 'fecha de valor', 'f. valor', 'data valor', 'value date'],
        'text' => ['concepto', 'descripcion', 'movimiento', 'detalle', 'observaciones', 'mas datos', 'concepte', 'description'],
        'amount' => ['importe', 'import', 'cantidad', 'amount'],
        'charge' => ['cargo', 'cargos', 'debe', 'adeudo', 'adeudos', 'pagos', 'gastos', 'salidas'],
        'credit' => ['abono', 'abonos', 'haber', 'ingreso', 'ingresos', 'entradas'],
        'balance' => ['saldo', 'saldo contable', 'saldo disponible', 'balance'],
    ];

    public function __construct(private SpreadsheetCellsDTO $sheet) {}

    /**
     * The first row that names a day and an amount as banks do; null when none does
     */
    public function proposal(): ?StatementColumns
    {
        foreach ($this->headerCandidates() as $row) {
            $columns = $this->proposalIn($row);

            if ($columns instanceof StatementColumns) {
                return $columns;
            }
        }

        return null;
    }

    /**
     * What a row would propose as the header
     */
    public function proposalIn(int $rowNumber): ?StatementColumns
    {
        $headers = array_filter($this->headersIn($rowNumber), static fn (string $header): bool => $header !== '');
        $found = [];

        foreach (self::KNOWN as $column => $names) {
            foreach ($names as $name) {
                foreach ($headers as $index => $header) {
                    if ($this->headerKey($header) === $name) {
                        $found[$column][] = $header;
                        unset($headers[$index]);
                    }
                }
            }

            $found[$column] = array_slice($found[$column] ?? [], 0, $column === 'text' ? StatementColumns::MAX_TEXTS : 1);
        }

        if ($found['amount'] !== []) {
            [$found['charge'], $found['credit']] = [[], []];
        }

        try {
            return StatementColumns::fromArray($found);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The rows that may be the header, to choose among them. Never a movement, which is not read when it
     * is taken for one, and whose texts would be remembered.
     *
     * @return list<int>
     */
    public function headerCandidates(): array
    {
        $rows = array_filter(array_slice($this->sheet->rows, 0, self::HEADER_WITHIN), static fn (SpreadsheetCellsRowDTO $row): bool => count(array_filter($row->cells, static fn (string $cell): bool => $cell !== '')) >= 2 && ! self::looksLikeMove($row));

        return array_values(array_map(static fn (SpreadsheetCellsRowDTO $row): int => $row->number, $rows));
    }

    /**
     * The texts of a row as headers, by column: one repeated says which of them it is
     *
     * @return list<string>
     */
    public function headersIn(int $rowNumber): array
    {
        $row = array_find($this->sheet->rows, static fn (SpreadsheetCellsRowDTO $row): bool => $row->number === $rowNumber);
        $seen = [];
        $headers = [];

        foreach ($row->cells ?? [] as $cell) {
            $key = SpreadsheetHeader::normalise($cell);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $headers[] = $cell !== '' && $seen[$key] > 1 ? $cell.' ('.$seen[$key].')' : $cell;
        }

        return $headers;
    }

    /**
     * The accounts written above the first movement, where a bank says whose statement it is. Never
     * those of the movements: a transfer names the other account.
     *
     * @return list<Iban>
     */
    public function ibans(): array
    {
        $ibans = [];

        foreach (array_slice($this->sheet->rows, 0, self::HEADER_WITHIN) as $row) {
            if (self::looksLikeMove($row)) {
                break;
            }

            array_push($ibans, ...StatementText::ibansIn(implode(' | ', $row->cells)));
        }

        return $ibans;
    }

    /**
     * The first row that has every column chosen; null when the bank has changed them
     */
    public function headerRowOf(StatementColumns $columns): ?int
    {
        return array_find($this->headerCandidates(), fn (int $row): bool => $this->places($row, $columns) !== null);
    }

    /**
     * @throws StatementUnreadableException saying the row and the column, never what they hold
     */
    public function read(StatementColumns $columns): Statement
    {
        $headerRow = $this->headerRowOf($columns);
        $places = $headerRow === null ? null : $this->places($headerRow, $columns);

        if ($places === null) {
            throw StatementUnreadableException::because(StatementProblem::Columns);
        }

        $rows = array_values(array_filter($this->sheet->rows, static fn (SpreadsheetCellsRowDTO $row): bool => $row->number > $headerRow));
        $dayAt = $places[(string) $columns->of(StatementColumn::Day)];
        $last = array_find_key(array_reverse($rows, preserve_keys: true), static fn (SpreadsheetCellsRowDTO $row): bool => SheetCells::day($row->cell($dayAt)) instanceof DateTimeImmutable);

        if ($last === null) {
            throw StatementUnreadableException::because(StatementProblem::Empty);
        }

        // Below the last day there should only be totals and notes: which rows are left is told
        $moves = array_map(static fn (SpreadsheetCellsRowDTO $row): StatementMove => self::move($row, $columns, $places), array_slice($rows, 0, $last + 1));

        $left = array_map(static fn (SpreadsheetCellsRowDTO $row): int => $row->number, array_slice($rows, $last + 1));

        return $moves === []
            ? throw StatementUnreadableException::because(StatementProblem::Empty)
            : $this->statement($moves, $left, $this->hasMovesAbove((int) $headerRow, $columns, $places) ? [StatementNotice::Above] : []);
    }

    /**
     * Whether a row has a day and an amount, wherever they are
     */
    private static function looksLikeMove(SpreadsheetCellsRowDTO $row): bool
    {
        return array_any($row->cells, static fn (string $cell): bool => SheetCells::day($cell) instanceof DateTimeImmutable)
            && array_any($row->cells, static fn (string $cell): bool => SheetCells::amount($cell) instanceof Money && ! SheetCells::day($cell) instanceof DateTimeImmutable);
    }

    /**
     * Whether something above the header reads as a movement of its table
     *
     * @param  array<string, int>  $places
     */
    private function hasMovesAbove(int $headerRow, StatementColumns $columns, array $places): bool
    {
        $amounts = array_filter(array_map($columns->of(...), [StatementColumn::Amount, StatementColumn::Charge, StatementColumn::Credit]));
        $dayAt = $places[(string) $columns->of(StatementColumn::Day)];

        return array_any($this->sheet->rows, static fn (SpreadsheetCellsRowDTO $row): bool => $row->number < $headerRow
            && SheetCells::day($row->cell($dayAt)) instanceof DateTimeImmutable
            && array_any($amounts, static fn (string $header): bool => SheetCells::amount($row->cell($places[$header])) instanceof Money));
    }

    /**
     * Where each column chosen is in a row
     *
     * @return array<string, int>|null
     */
    private function places(int $rowNumber, StatementColumns $columns): ?array
    {
        $keys = array_map(SpreadsheetHeader::normalise(...), $this->headersIn($rowNumber));
        $places = [];

        foreach ($columns->all() as $header) {
            $place = array_search(SpreadsheetHeader::normalise($header), $keys, true);

            if (! is_int($place)) {
                return null;
            }

            $places[$header] = $place;
        }

        return $places;
    }

    /**
     * @param  array<string, int>  $places
     */
    private static function move(SpreadsheetCellsRowDTO $row, StatementColumns $columns, array $places): StatementMove
    {
        $cell = static fn (StatementColumn $column): string => $columns->of($column) === null ? '' : $row->cell($places[$columns->of($column)]);
        $amountIn = static function (StatementColumn $column) use ($cell, $row): ?Money {
            $written = $cell($column);

            return $written === '' ? null : SheetCells::amount($written) ?? throw StatementUnreadableException::because(StatementProblem::Amount, $row->number, $column);
        };

        $day = SheetCells::day($cell(StatementColumn::Day)) ?? throw StatementUnreadableException::because(StatementProblem::Day, $row->number, StatementColumn::Day);
        $texts = array_unique(array_filter(array_map(static fn (string $header): string => $row->cell($places[$header]), $columns->texts()), static fn (string $text): bool => $text !== ''));

        return new StatementMove(
            row: $row->number,
            on: $day,
            valueOn: SheetCells::day($cell(StatementColumn::ValueDay)),
            amount: $columns->of(StatementColumn::Amount) === null
                ? self::apart($amountIn(StatementColumn::Charge), $amountIn(StatementColumn::Credit), $row->number)
                : $amountIn(StatementColumn::Amount) ?? throw StatementUnreadableException::because(StatementProblem::Amount, $row->number, StatementColumn::Amount),
            text: StatementText::clean(implode(' ', $texts)),
            balance: $amountIn(StatementColumn::Balance),
        );
    }

    /**
     * Some banks write a charge below zero and some do not: the column says it already. A zero is
     * how others leave one empty.
     */
    private static function apart(?Money $charge, ?Money $credit, int $row): Money
    {
        [$out, $in] = [abs($charge->cents ?? 0), abs($credit->cents ?? 0)];

        if (($out !== 0 && $in !== 0) || (! $charge instanceof Money && ! $credit instanceof Money)) {
            throw StatementUnreadableException::because(StatementProblem::Amount, $row, StatementColumn::Charge);
        }

        return Money::fromCents($in - $out);
    }

    /**
     * @param  non-empty-list<StatementMove>  $moves  as they are in the sheet
     * @param  list<int>  $passedOver
     * @param  list<StatementNotice>  $notices
     */
    private function statement(array $moves, array $passedOver, array $notices): Statement
    {
        $first = $moves[0]->on;
        $last = array_last($moves)->on;
        $backwards = array_reverse($moves);
        $hasBalances = array_all($moves, static fn (StatementMove $move): bool => $move->balance instanceof Money);
        // Newest first is the usual way: only within a single day do the balances have to tell
        $isBackwards = $first == $last ? ! $hasBalances || $this->follow($backwards) || ! $this->follow($moves) : $first > $last;
        $moves = $isBackwards ? $backwards : $moves;
        $isTrusted = $hasBalances && $this->follow($moves);
        $opening = $isTrusted ? $moves[0]->balance?->minus($moves[0]->amount) : null;
        $closing = $isTrusted ? array_last($moves)->balance : null;
        $days = array_map(static fn (StatementMove $move): DateTimeImmutable => $move->on, $moves);
        $moving = array_values(array_filter($moves, static fn (StatementMove $move): bool => $move->amount->cents !== 0));

        return new Statement(
            from: min($days),
            to: max($days),
            moves: $moving === [] ? throw StatementUnreadableException::because(StatementProblem::Empty) : $moving,
            opening: $opening,
            closing: $closing,
            notices: $hasBalances && ! $isTrusted ? [...$notices, StatementNotice::Balances] : $notices,
            passedOver: $passedOver,
        );
    }

    /**
     * Whether each balance is the one before with its movement
     *
     * @param  list<StatementMove>  $moves  oldest first
     */
    private function follow(array $moves): bool
    {
        foreach ($moves as $index => $move) {
            $before = $moves[$index - 1]->balance ?? null;

            if ($before instanceof Money && $move->balance?->cents !== $before->plus($move->amount)->cents) {
                return false;
            }
        }

        return true;
    }

    /**
     * Without what banks add to say it is in euros
     */
    private function headerKey(string $header): string
    {
        return trim((string) preg_replace('/\s*(?:\(\s*(?:eur|euros|€)?\s*\)|\b(?:eur|euros)\b|€)\s*$/iu', '', SpreadsheetHeader::normalise(str_replace('€', '', $header))));
    }
}
