<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use DateTimeInterface;
use Modules\Treasury\Application\DTOs\PreviousAccountsDTO;
use Modules\Treasury\Application\DTOs\YearAccountsDTO;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PreviousYearStanding;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceSheet;
use Modules\Treasury\Domain\ValueObjects\Accounts\BudgetOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\CategoryResult;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantOutcome;
use Modules\Treasury\Domain\ValueObjects\Accounts\IncomeStatement;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;

/**
 * How the annual accounts read outside the panel: on the sheet to print and in their files. What is
 * pending, lent or deposited is told by section and never by its concept, which may name somebody:
 * what is signed is what is published.
 *
 * @phpstan-type Row array{name: string, section: string|null, amount: Money, previous: Money|null, isOnlyCompared: bool}
 */
final class AnnualAccountsTexts
{
    public const string PROVISIONAL = 'open';

    public const string OUTDATED = 'outdated';

    public const string WAITING = 'closed';

    public const string APPROVED = 'approved';

    /**
     * How they stand, which is always said with them
     *
     * @return self::PROVISIONAL|self::OUTDATED|self::WAITING|self::APPROVED
     */
    public static function standing(FiscalYear $year): string
    {
        return match (true) {
            $year->isOpen() => self::PROVISIONAL,
            $year->status === FiscalYearStatus::Approved => self::APPROVED,
            $year->isOutdated => self::OUTDATED,
            default => self::WAITING,
        };
    }

    /**
     * Nobody signs what is going to change
     */
    public static function areSigned(FiscalYear $year): bool
    {
        return in_array(self::standing($year), [self::WAITING, self::APPROVED], true);
    }

    /**
     * What they are and how they stand: label and value. Who closed them is not in it. Of the year
     * before, only what has to be said: that it is not compared, and why, or that it may still change.
     *
     * @return list<array{string, string|DateTimeInterface}>
     */
    public static function facts(YearAccountsDTO $closing, ?TreasuryAnnualAccountsModel $kept, ?PreviousAccountsDTO $previous = null): array
    {
        $isKept = ! $closing->year->isOpen();
        // Approved while this was being read: they still say they wait, so nothing of the assembly goes with them
        $isApproved = self::standing($closing->year) === self::APPROVED;
        $facts = [
            [self::text('facts.period'), TreasuryTexts::period($closing->accounts->startsOn, $closing->accounts->endsOn)],
            [self::text('facts.standing'), self::text('standings.'.self::standing($closing->year))],
            [self::text('facts.closed_on'), $isKept && $kept?->closed_at !== null ? app(TimezoneServiceInterface::class)->toDisplay($kept->closed_at)->setTime(0, 0) : null],
            [self::text('facts.assembly_on'), $isApproved ? $kept?->assembly_on : null],
            [self::text('facts.minutes'), $isApproved ? $kept?->minutes : null],
            [(string) __('treasury::personal_data.removal.accounts_fact'), $isKept ? self::nameRemoved($kept) : null],
            [self::text('facts.previous'), $previous instanceof PreviousAccountsDTO && $previous->standing !== PreviousYearStanding::Approved
                ? self::text('previous.'.$previous->standing->value, ['year' => $previous->year])
                : null],
        ];

        return array_values(array_filter($facts, static fn (array $fact): bool => $fact[1] !== null));
    }

    /**
     * That they do not read as they did, since somebody asked for their name to go; null while they do
     */
    public static function nameRemoved(?TreasuryAnnualAccountsModel $kept): ?string
    {
        return $kept?->names_removed_at === null
            ? null
            : (string) __('treasury::personal_data.removal.accounts_notice', ['day' => app(TimezoneServiceInterface::class)->format($kept->names_removed_at, 'd/m/Y')]);
    }

    /**
     * The lines of the official income statement there is something of, each with its categories.
     * Expenses are below zero. Next to those of the year before, also the ones only that year had, and
     * a line one of them had nothing of is zero in it: such a zero of this year is only told compared.
     * Categories are not compared: they may be called
     * otherwise, or go to another line, from one year to the next.
     *
     * @return list<array{line: string, amount: Money, previous: Money|null, isOnlyCompared: bool, categories: list<array{string, Money}>}>
     */
    public static function result(IncomeStatement $result, ?IncomeStatement $previous = null): array
    {
        $signed = static fn (CategoryResult $category): Money => $category->type === CategoryType::Expense ? Money::zero()->minus($category->total()) : $category->total();
        $lines = [];
        [$now, $before] = [$result->byLine(), $previous?->byLine()];

        foreach (ModelLine::cases() as $line) {
            if (! isset($now[$line->value]) && ! isset($before[$line->value])) {
                continue;
            }

            $lines[] = [
                'line' => self::line($line),
                'amount' => $now[$line->value] ?? Money::zero(),
                'previous' => $before === null ? null : $before[$line->value] ?? Money::zero(),
                'isOnlyCompared' => ! isset($now[$line->value]),
                'categories' => array_values(array_map(
                    static fn (CategoryResult $category): array => [$category->name, $signed($category)],
                    array_filter($result->categories, static fn (CategoryResult $category): bool => $category->line === $line),
                )),
            ];
        }

        return $lines;
    }

    /**
     * What there is, what is owed and what is its own, each with what it adds up to. Next to those of
     * the year before they go by section, also the ones only that year had, and what each is made of
     * below it, which is not compared. What such a section adds up to this year is only told compared:
     * otherwise its parts are told in its place.
     *
     * @return list<array{rows: list<Row>, total: string, amount: Money, previous: Money|null}> a row with a section is a part of it
     */
    public static function balance(BalanceSheet $balance, ?BalanceSheet $previous = null): array
    {
        $row = static fn (string $name, Money $amount, ?Money $before = null, ?string $section = null, bool $isOnlyCompared = false): array => [
            'name' => $name, 'section' => $section, 'amount' => $amount, 'previous' => $before, 'isOnlyCompared' => $isOnlyCompared,
        ];
        $sides = [];

        foreach ([true, false] as $assets) {
            $sides[] = [
                'rows' => $previous instanceof BalanceSheet
                    ? self::sections($balance, $previous, $assets, $row)
                    : array_map(static fn (array $told): array => $row(...$told), self::side($balance, $assets)),
                'total' => TreasuryTexts::text('closing.totals.'.($assets ? 'assets' : 'debts')),
                'amount' => $assets ? $balance->assets() : $balance->debts(),
                'previous' => $assets ? $previous?->assets() : $previous?->debts(),
            ];
        }

        $before = $previous instanceof BalanceSheet ? array_column(self::own($previous), 1) : [];

        return [...$sides, [
            'rows' => array_map(static fn (array $told, ?Money $of): array => $row($told[0], $told[1], $of), self::own($balance), array_pad($before, count(self::own($balance)), null)),
            'total' => TreasuryTexts::text('closing.totals.net_worth'),
            'amount' => $balance->netWorth(),
            'previous' => $previous?->netWorth(),
        ]];
    }

    /**
     * @param  Closure(string, Money, ?Money, ?string, bool): Row  $row
     * @return list<Row>
     */
    private static function sections(BalanceSheet $balance, BalanceSheet $previous, bool $assets, Closure $row): array
    {
        $rows = [];

        foreach (BalanceSection::of($assets) as $section) {
            $items = $balance->of($section);

            if ($items === [] && $previous->of($section) === []) {
                continue;
            }

            $name = self::text('sections.'.$section->value);
            $parts = self::side(new BalanceSheet($items, Money::zero(), Money::zero(), Money::zero()), $assets);

            // One that is all of its section and is called as it says nothing else
            if (count($parts) === 1 && $parts[0][0] === $name) {
                $parts = [];
            }

            $rows[] = $row($name, $balance->total($section), $previous->total($section), null, $items === [] || $parts !== []);

            foreach ($parts as [$part, $amount]) {
                $rows[] = $row($part, $amount, null, $name, false);
            }
        }

        return $rows;
    }

    /**
     * What there is, or what is owed: each account on its own, overdrawn or not, and the rest added up by section and year
     *
     * @return list<array{string, Money}>
     */
    public static function side(BalanceSheet $balance, bool $assets): array
    {
        $rows = [];

        foreach (BalanceSection::of($assets) as $section) {
            foreach ($balance->of($section) as $item) {
                $name = match ($section) {
                    BalanceSection::Treasury => $item->name,
                    BalanceSection::Overdrafts => self::text('overdrawn', ['name' => $item->name]),
                    default => self::sectionOf($item),
                };
                // Two accounts may be called the same, so they are never added up
                $key = in_array($section, [BalanceSection::Treasury, BalanceSection::Overdrafts], true) ? 'account '.count($rows) : $name;
                $rows[$key] = [$name, isset($rows[$key]) ? $rows[$key][1]->plus($item->amount) : $item->amount];
            }
        }

        return array_values($rows);
    }

    /**
     * What is its own, which adds up to its net worth
     *
     * @return list<array{string, Money}>
     */
    public static function own(BalanceSheet $balance): array
    {
        return [
            [TreasuryTexts::text('closing.balance.social_fund'), $balance->socialFund],
            [TreasuryTexts::text('closing.balance.earlier_surplus'), $balance->earlierSurplus],
            [TreasuryTexts::text('closing.balance.surplus'), $balance->surplus],
        ];
    }

    /**
     * «Pendiente de cobro, de 2026»
     */
    public static function sectionOf(BalanceItem $item): string
    {
        $section = self::text('sections.'.$item->section->value);

        return match (true) {
            $item->detail !== null => TreasuryTexts::text('closing.balance.of_year', ['section' => $section, 'year' => $item->detail]),
            in_array($item->section, [BalanceSection::Receivables, BalanceSection::Payables], true) => self::text('from_before', ['section' => $section]),
            default => $section,
        };
    }

    /**
     * Which budget they are compared with
     */
    public static function budget(BudgetOutcome $budget): string
    {
        return $budget->version === null
            ? self::text('no_budget')
            : TreasuryTexts::text('budgets.versions.approved', ['version' => (string) $budget->version, 'day' => $budget->assemblyOn?->format('d/m/Y') ?? '', 'minutes' => (string) $budget->minutes]);
    }

    /**
     * Each category with what was expected and what there has been, and what each type adds up to
     *
     * @return list<array{name: string, type: CategoryType|null, planned: Money|null, actual: Money, difference: Money|null, isTotal: bool}> the totals are of no type
     */
    public static function budgetRows(BudgetOutcome $budget): array
    {
        $isCompared = $budget->version !== null;
        $row = static fn (string $name, ?CategoryType $type, ?Money $planned, Money $actual): array => [
            'name' => $name, 'type' => $type, 'planned' => $planned, 'actual' => $actual,
            'difference' => $isCompared ? $actual->minus($planned ?? Money::zero()) : null, 'isTotal' => ! $type instanceof CategoryType,
        ];
        $rows = [];

        foreach ([CategoryType::Income, CategoryType::Expense] as $type) {
            foreach ($budget->of($type) as $category) {
                $rows[] = $row($category->name, $type, $category->planned, $category->actual);
            }

            $rows[] = $row(TreasuryTexts::text('budgets.table.totals.'.$type->value), null, $budget->planned($type), $budget->actual($type));
        }

        $planned = $budget->planned(CategoryType::Income)?->minus($budget->planned(CategoryType::Expense) ?? Money::zero());
        $rows[] = $row(TreasuryTexts::text('budgets.table.totals.result'), null, $planned, $budget->actual(CategoryType::Income)->minus($budget->actual(CategoryType::Expense)));

        return $rows;
    }

    /**
     * Those that say something of the year: one closed in an earlier one stays in the accounts for ever,
     * with nothing in it
     *
     * @param  list<GrantOutcome>  $grants
     * @return list<GrantOutcome>
     */
    public static function grants(array $grants): array
    {
        return array_values(array_filter($grants, static fn (GrantOutcome $grant): bool => $grant->status !== GrantStatus::Closed
            || array_any([$grant->received, $grant->spent, $grant->repaid, $grant->income, $grant->position], static fn (Money $amount): bool => $amount->cents !== 0)));
    }

    public static function line(ModelLine $line): string
    {
        return TreasuryTexts::text('categories.lines.'.$line->value);
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('annual_accounts.'.$key, $replace);
    }
}
