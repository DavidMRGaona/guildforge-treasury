<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Modules\Treasury\Application\DTOs\ActivityYearDTO;
use Modules\Treasury\Application\DTOs\SettlementDTO;
use Modules\Treasury\Application\DTOs\SettlementLineDTO;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\Accounts\BudgetOutcome;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;

/**
 * What the tables of amounts by category say, for their view (`budget-table`)
 *
 * @phpstan-type Cell array{text: string, class: string}
 * @phpstan-type Row array{name: string, notes: list<Cell>, cells: list<Cell>, isTotal: bool}
 * @phpstan-type Table array{name?: string, columns: list<array{label: string, class: string}>, rows: list<Row>}
 */
final class BudgetTables
{
    private const array TYPES = [CategoryType::Income, CategoryType::Expense];

    /**
     * What a version expects of each category
     *
     * @return Table
     */
    public static function version(TreasuryBudgetModel $budget): array
    {
        $rows = [];

        foreach (self::TYPES as $type) {
            foreach (self::linesOf($budget, $type) as $line) {
                $notes = [];

                if ($line->category_name === null && ! $line->category->is_active) {
                    $notes[] = self::cell(self::text('table.switched_off'));
                }

                if ($line->category_name !== null && $line->category_name !== $line->category->name) {
                    $notes[] = self::cell(self::text('table.name_now', ['name' => $line->category->name]));
                }

                $rows[] = self::row($line->category_name ?? $line->category->name, $notes, [self::cell(self::money($line->amount_cents))]);
            }

            $rows[] = self::row(self::text('table.totals.'.$type->value), [], [self::cell(TreasuryTexts::money(self::planned($budget, $type)))], isTotal: true);
        }

        $rows[] = self::row(self::text('table.totals.result'), [], [self::cell(TreasuryTexts::money(self::plannedResult($budget)))], isTotal: true);

        return ['columns' => [['label' => self::text('table.planned'), 'class' => '']], 'rows' => $rows];
    }

    /**
     * What was expected against what there has been. With no budget there is nothing to compare.
     *
     * @param  list<ActivityYearDTO>  $years  told apart when there is more than one
     * @return Table
     */
    public static function settlement(SettlementDTO $settlement, array $years = []): array
    {
        // One says the same as the total. More than three have no room for a column each, so they are
        // told under the name at every width
        $told = count($years) > 1 ? $years : [];
        $years = count($told) > 3 ? [] : $told;
        $isCompared = $settlement->budget instanceof Budget;
        $rows = [];

        foreach (self::TYPES as $type) {
            foreach ($settlement->of($type) as $line) {
                $rows[] = self::settlementRow($line, $isCompared, $years, $told);
            }

            $rows[] = self::totalRow(
                self::text('table.totals.'.$type->value),
                $settlement->planned($type),
                $settlement->actual($type),
                array_map(static fn (ActivityYearDTO $year): Money => $type === CategoryType::Income ? $year->income : $year->expenses, $years),
            );
        }

        $rows[] = self::totalRow(self::text('table.totals.result'), $settlement->plannedResult(), $settlement->actualResult(), array_map(static fn (ActivityYearDTO $year): Money => $year->result(), $years));

        return [
            'columns' => [
                ...array_map(static fn (ActivityYearDTO $year): array => ['label' => $year->label, 'class' => 'from-xl'], $years),
                ...self::comparedColumns($isCompared),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * The same, as the accounts of a year keep it
     *
     * @return Table
     */
    public static function outcome(BudgetOutcome $outcome): array
    {
        $isCompared = $outcome->version !== null;
        $rows = [];

        foreach (self::TYPES as $type) {
            foreach ($outcome->of($type) as $category) {
                $rows[] = self::settlementRow(SettlementLineDTO::ofAccounts($category), $isCompared, [], []);
            }

            $rows[] = self::totalRow(self::text('table.totals.'.$type->value), $outcome->planned($type), $outcome->actual($type), []);
        }

        $planned = $outcome->planned(CategoryType::Income)?->minus($outcome->planned(CategoryType::Expense) ?? Money::zero());
        $rows[] = self::totalRow(self::text('table.totals.result'), $planned, $outcome->actual(CategoryType::Income)->minus($outcome->actual(CategoryType::Expense)), []);

        return ['columns' => self::comparedColumns($isCompared), 'rows' => $rows];
    }

    /**
     * What the column of the categories is called
     */
    public static function categoryHeading(): string
    {
        return self::text('table.category');
    }

    /**
     * @return list<array{label: string, class: string}>
     */
    private static function comparedColumns(bool $isCompared): array
    {
        return [
            ...($isCompared ? [['label' => self::text('table.planned'), 'class' => 'from-sm']] : []),
            ['label' => self::text('table.actual'), 'class' => ''],
            ...($isCompared ? [['label' => self::text('table.difference'), 'class' => 'from-sm'], ['label' => self::text('table.executed'), 'class' => 'from-xl']] : []),
        ];
    }

    /**
     * What there has been of an activity, year by year
     *
     * @param  list<ActivityYearDTO>  $years
     * @return Table
     */
    public static function years(array $years): array
    {
        return [
            'name' => TreasuryTexts::text('years.fields.label'),
            'columns' => [
                ['label' => self::text('table.totals.income'), 'class' => 'from-sm'],
                ['label' => self::text('table.totals.expense'), 'class' => 'from-sm'],
                ['label' => self::text('table.totals.result'), 'class' => ''],
            ],
            'rows' => array_map(static fn (ActivityYearDTO $year): array => self::row(
                $year->label,
                [self::cell(self::text('table.year_on_phones', ['income' => TreasuryTexts::money($year->income), 'expenses' => TreasuryTexts::money($year->expenses)]), 'below-sm')],
                [self::cell(TreasuryTexts::money($year->income)), self::cell(TreasuryTexts::money($year->expenses)), self::cell(TreasuryTexts::money($year->result()))],
            ), $years),
        ];
    }

    public static function planned(TreasuryBudgetModel $budget, CategoryType $type): Money
    {
        return Money::sum(array_map(static fn (TreasuryBudgetLineModel $line): Money => Money::fromCents($line->amount_cents), self::linesOf($budget, $type)));
    }

    public static function plannedResult(TreasuryBudgetModel $budget): Money
    {
        return self::planned($budget, CategoryType::Income)->minus(self::planned($budget, CategoryType::Expense));
    }

    /**
     * Where a category goes among those of its type: in the order of the income statement, then by name
     *
     * @return array{int, string}
     */
    public static function order(TreasuryCategoryModel $category): array
    {
        return [(int) array_search(ModelLine::tryFrom((string) $category->model_line), ModelLine::cases(), true), mb_strtolower($category->name)];
    }

    /**
     * Those of a type, in their order
     *
     * @return list<TreasuryBudgetLineModel>
     */
    public static function linesOf(TreasuryBudgetModel $budget, CategoryType $type): array
    {
        return array_values($budget->lines
            ->filter(static fn (TreasuryBudgetLineModel $line): bool => $line->category->type === $type->value)
            ->sortBy(static fn (TreasuryBudgetLineModel $line): array => self::order($line->category))
            ->all());
    }

    /**
     * @param  list<ActivityYearDTO>  $years  those with a column
     * @param  list<ActivityYearDTO>  $told  those told under the name where they have none
     * @return Row
     */
    private static function settlementRow(SettlementLineDTO $line, bool $isCompared, array $years, array $told): array
    {
        $notes = [];

        if ($line->nameNow !== null) {
            $notes[] = self::cell(self::text('table.name_now', ['name' => $line->nameNow]));
        }

        if ($isCompared && ! $line->planned instanceof Money) {
            $notes[] = self::cell(self::text('table.unplanned'));
        }

        $executed = $line->executed();
        $below = [];

        if ($executed !== null) {
            $below[] = self::cell(self::text('table.executed_note', ['percent' => (string) $executed]), 'below-xl');
        }

        // Those with nothing of the category are left out
        $byYear = array_map(static fn (ActivityYearDTO $year): string => self::text('table.year_note', ['year' => $year->label, 'amount' => TreasuryTexts::money($year->byCategory[$line->categoryId])]),
            array_values(array_filter($told, static fn (ActivityYearDTO $year): bool => isset($year->byCategory[$line->categoryId]))));

        if ($byYear !== []) {
            $below[] = self::cell(implode(' · ', $byYear), $years === [] ? '' : 'below-xl');
        }

        return self::compared(
            $line->name,
            $notes,
            $below,
            $line->planned,
            $line->actual,
            $isCompared ? $line->difference() : null,
            // Spending more than was expected is what the board looks for
            $line->type === CategoryType::Expense ? 'bad' : 'good',
            $executed === null ? '—' : self::text('table.percent', ['percent' => (string) $executed]),
            array_map(static fn (ActivityYearDTO $year): ?Money => $year->byCategory[$line->categoryId] ?? null, $years),
        );
    }

    /**
     * @param  list<Money>  $years
     * @return Row
     */
    private static function totalRow(string $name, ?Money $planned, Money $actual, array $years): array
    {
        return self::compared($name, [], [], $planned, $actual, $planned instanceof Money ? $actual->minus($planned) : null, '', '', $years, isTotal: true);
    }

    /**
     * On phones, where only what there has been has room, the rest goes under the name
     *
     * @param  list<Cell>  $notes
     * @param  list<Cell>  $below  what goes after what was expected
     * @param  Money|null  $difference  none when there is nothing to compare with
     * @param  string  $above  how a difference above zero is coloured
     * @param  list<Money|null>  $years
     * @return Row
     */
    private static function compared(string $name, array $notes, array $below, ?Money $planned, Money $actual, ?Money $difference, string $above, string $executed, array $years, bool $isTotal = false): array
    {
        $expected = $planned instanceof Money ? TreasuryTexts::money($planned) : '—';
        $cells = array_map(static fn (?Money $money): array => self::cell($money instanceof Money ? TreasuryTexts::money($money) : '—'), $years);

        if ($difference instanceof Money) {
            $over = TreasuryTexts::signedMoney($difference);
            $notes[] = self::cell(self::text('table.on_phones', ['planned' => $expected, 'difference' => $over]), 'below-sm');
            $cells[] = self::cell($expected);
            $cells[] = self::cell(TreasuryTexts::money($actual));
            $cells[] = self::cell($over, $difference->isPositive() ? $above : '');
            $cells[] = self::cell($executed);
        } else {
            $cells[] = self::cell(TreasuryTexts::money($actual));
        }

        return self::row($name, [...$notes, ...$below], $cells, $isTotal);
    }

    /**
     * @param  list<Cell>  $notes
     * @param  list<Cell>  $cells
     * @return Row
     */
    private static function row(string $name, array $notes, array $cells, bool $isTotal = false): array
    {
        return ['name' => $name, 'notes' => $notes, 'cells' => $cells, 'isTotal' => $isTotal];
    }

    /**
     * @return Cell
     */
    private static function cell(string $text, string $class = ''): array
    {
        return ['text' => $text, 'class' => $class];
    }

    private static function money(int $cents): string
    {
        return TreasuryTexts::money(Money::fromCents($cents));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('budgets.'.$key, $replace);
    }
}
