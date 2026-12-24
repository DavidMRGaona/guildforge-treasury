<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\ValueObjects\Accounts\ActivityOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceSheet;
use Modules\Treasury\Domain\ValueObjects\Accounts\BudgetOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\CategoryResult;
use Modules\Treasury\Domain\ValueObjects\Accounts\CheckedBalance;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\IncomeStatement;
use Modules\Treasury\Domain\ValueObjects\Accounts\PlannedCategory;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the tables of the annual accounts say, for their view (`budget-table`). Phones have room for
 * one amount: the others go under the name.
 *
 * @phpstan-import-type Cell from BudgetTables
 * @phpstan-import-type Row from BudgetTables
 * @phpstan-import-type Table from BudgetTables
 */
final class ClosingTables
{
    private const array TYPES = [CategoryType::Income, CategoryType::Expense];

    /**
     * The five figures everything else explains
     *
     * @return Table
     */
    public static function summary(AnnualAccounts $accounts): array
    {
        return self::table(self::text('summary.concept'), [self::column('amount')], [
            self::row(self::text('totals.income'), [$accounts->result->total(CategoryType::Income)]),
            self::row(self::text('totals.expense'), [$accounts->result->total(CategoryType::Expense)]),
            self::row(self::text('totals.surplus'), [$accounts->result->surplus()], isTotal: true),
            self::row(self::text('totals.assets'), [$accounts->balance->assets()]),
            self::row(self::text('totals.debts'), [$accounts->balance->debts()]),
            self::row(self::text('totals.net_worth'), [$accounts->balance->netWorth()], isTotal: true),
        ]);
    }

    /**
     * In the place of figures that cannot be read
     *
     * @return Table
     */
    public static function unreadable(): array
    {
        return self::table(self::text('unreadable.title'), [], [self::row(self::text('unreadable.see'), [])]);
    }

    /**
     * Each category, with what the ledger says and what is adjusted when it is closed
     *
     * @return Table
     */
    public static function result(IncomeStatement $result): array
    {
        $rows = [];

        foreach (self::TYPES as $type) {
            foreach ($result->of($type) as $category) {
                $rows[] = self::resultRow($category->name, $category->book, $category->adjustments);
            }

            $rows[] = self::resultRow(
                self::text('totals.'.$type->value),
                Money::sum(array_map(static fn (CategoryResult $category): Money => $category->book, $result->of($type))),
                Money::sum(array_map(static fn (CategoryResult $category): Money => $category->adjustments, $result->of($type))),
                isTotal: true,
            );
        }

        $rows[] = self::row(self::text('totals.surplus'), [null, null, $result->surplus()], isTotal: true);

        return self::table(BudgetTables::categoryHeading(), [self::column('book', 'from-sm'), self::column('adjustments', 'from-sm'), self::column('year')], $rows);
    }

    /**
     * The same, by the lines of the official income statement for the smallest entities
     *
     * @return Table
     */
    public static function lines(IncomeStatement $result): array
    {
        $rows = [];

        foreach ($result->byLine() as $line => $amount) {
            $rows[] = self::row(TreasuryTexts::text('categories.lines.'.$line), [$amount]);
        }

        return self::table(self::text('lines.name'), [self::column('amount')], [...$rows, self::row(self::text('totals.surplus'), [$result->surplus()], isTotal: true)]);
    }

    /**
     * @return Table
     */
    public static function balance(BalanceSheet $balance): array
    {
        return self::table(self::text('balance.name'), [self::column('amount')], [
            ...self::bothSides($balance),
            self::row(self::text('balance.social_fund'), [$balance->socialFund]),
            self::row(self::text('balance.earlier_surplus'), [$balance->earlierSurplus]),
            self::row(self::text('balance.surplus'), [$balance->surplus]),
            self::row(self::text('totals.net_worth'), [$balance->netWorth()], isTotal: true),
        ]);
    }

    /**
     * What the first year started with, as it was called when its accounts were kept
     *
     * @return Table
     */
    public static function opening(AnnualAccounts $accounts): array
    {
        $opening = $accounts->openingBalance();

        return self::table(self::text('balance.name'), [self::column('amount')], [...self::bothSides($opening), self::row(self::text('balance.social_fund'), [$opening->socialFund], isTotal: true)]);
    }

    /**
     * What there is and what is owed, each with its total
     *
     * @return list<Row>
     */
    private static function bothSides(BalanceSheet $balance): array
    {
        $rows = [];

        foreach ([true, false] as $isAsset) {
            foreach (BalanceSection::of($isAsset) as $section) {
                foreach ($balance->of($section) as $item) {
                    $rows[] = self::row($item->name, [$item->amount], [self::cell(self::sectionOf($item))]);
                }
            }

            $rows[] = self::row(self::text($isAsset ? 'totals.assets' : 'totals.debts'), [$isAsset ? $balance->assets() : $balance->debts()], isTotal: true);
        }

        return $rows;
    }

    /**
     * What was expected against what counts in the year, as in the page of the budget
     *
     * @return Table
     */
    public static function budget(BudgetOutcome $outcome): array
    {
        return BudgetTables::outcome($outcome);
    }

    /**
     * What each activity has been in the year, and until then when it comes from before
     *
     * @param  list<ActivityOutcome>  $activities
     * @return Table
     */
    public static function activities(array $activities): array
    {
        $rows = [];

        foreach ($activities as $activity) {
            if ($activity->isOfYear()) {
                $rows[] = self::activityRow($activity);
            }
        }

        return self::table(self::text('activities.name'), [self::column('income', 'from-sm'), self::column('expense', 'from-sm'), self::column('result')], $rows);
    }

    /**
     * @param  list<GrantOutcome>  $grants
     * @return Table
     */
    public static function grants(array $grants): array
    {
        return self::table(
            self::text('grants.name'),
            [self::column('received', 'from-xl'), self::column('spent', 'from-xl'), self::column('repaid', 'from-xl'), self::column('grant_income')],
            array_map(static fn (GrantOutcome $grant): array => self::row($grant->label(), [$grant->received, $grant->spent, $grant->repaid, $grant->income], [
                self::cell($grant->activity.' · '.mb_strtolower(TreasuryTexts::text('grants.statuses.'.$grant->status->value))),
                self::cell(self::text('grants.moved', ['received' => TreasuryTexts::money($grant->received), 'spent' => TreasuryTexts::money($grant->spent), 'repaid' => TreasuryTexts::money($grant->repaid)]), 'below-xl'),
                ...($grant->position->cents === 0 ? [] : [self::cell(self::text($grant->position->isNegative() ? 'grants.unspent' : 'grants.receivable', ['amount' => TreasuryTexts::money($grant->position->isNegative() ? Money::zero()->minus($grant->position) : $grant->position)]))]),
            ]), $grants),
        );
    }

    /**
     * What every account had to be and what was found
     *
     * @param  list<CheckedBalance>  $checks
     * @return Table
     */
    public static function checks(array $checks): array
    {
        return self::table(self::text('checks.name'), [self::column('book'), self::column('real', 'from-sm')], array_map(static fn (CheckedBalance $check): array => self::row($check->name, [$check->book, $check->real], [
            self::cell(match (true) {
                ! $check->real instanceof Money => self::text('checks.unchecked'),
                $check->isSquared() => self::text('checks.squared'),
                default => self::text('checks.different', ['amount' => TreasuryTexts::signedMoney($check->real->minus($check->book))]),
            }),
        ]), $checks));
    }

    /**
     * «Pendiente de cobro, de 2025»
     */
    private static function sectionOf(BalanceItem $item): string
    {
        $section = self::text('balance.sections.'.$item->section->value);

        return $item->detail === null ? $section : self::text('balance.of_year', ['section' => $section, 'year' => $item->detail]);
    }

    /**
     * @return Row
     */
    private static function activityRow(ActivityOutcome $activity): array
    {
        $outcome = $activity->outcome;
        [$income, $expense] = [$outcome->inYear(CategoryType::Income), $outcome->inYear(CategoryType::Expense)];
        [$allIncome, $allExpense] = [$outcome->actual(CategoryType::Income), $outcome->actual(CategoryType::Expense)];
        $notes = [self::cell(self::text('activities.on_phones', ['income' => TreasuryTexts::money($income), 'expense' => TreasuryTexts::money($expense)]), 'below-sm')];

        if (array_any($outcome->categories, static fn (PlannedCategory $category): bool => $category->actual->cents !== $category->inYear->cents)) {
            $notes[] = self::cell(self::text('activities.until', ['income' => TreasuryTexts::money($allIncome), 'expense' => TreasuryTexts::money($allExpense)]));
        }

        if ($outcome->version !== null) {
            $notes[] = self::cell(self::text('activities.planned', [
                'income' => TreasuryTexts::money($outcome->planned(CategoryType::Income) ?? Money::zero()),
                'expense' => TreasuryTexts::money($outcome->planned(CategoryType::Expense) ?? Money::zero()),
            ]));
        }

        return self::row($activity->name, [$income, $expense, $income->minus($expense)], $notes);
    }

    /**
     * @return Row
     */
    private static function resultRow(string $name, Money $book, Money $adjustments, bool $isTotal = false): array
    {
        return self::row($name, [$book, $adjustments, $book->plus($adjustments)], $adjustments->cents === 0 ? [] : [
            self::cell(self::text('result.on_phones', ['book' => TreasuryTexts::money($book), 'adjustments' => TreasuryTexts::signedMoney($adjustments)]), 'below-sm'),
        ], $isTotal);
    }

    /**
     * @param  list<array{label: string, class: string}>  $columns
     * @param  list<Row>  $rows
     * @return Table
     */
    private static function table(string $name, array $columns, array $rows): array
    {
        return ['name' => $name, 'columns' => $columns, 'rows' => $rows];
    }

    /**
     * @return array{label: string, class: string}
     */
    private static function column(string $name, string $class = ''): array
    {
        return ['label' => self::text('columns.'.$name), 'class' => $class];
    }

    /**
     * @param  list<Money|null>  $amounts
     * @param  list<Cell>  $notes
     * @return Row
     */
    private static function row(string $name, array $amounts, array $notes = [], bool $isTotal = false): array
    {
        return [
            'name' => $name,
            'notes' => $notes,
            'cells' => array_map(static fn (?Money $amount): array => self::cell($amount instanceof Money ? TreasuryTexts::money($amount) : '—'), $amounts),
            'isTotal' => $isTotal,
        ];
    }

    /**
     * @return Cell
     */
    private static function cell(string $text, string $class = ''): array
    {
        return ['text' => $text, 'class' => $class];
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('closing.'.$key, $replace);
    }
}
