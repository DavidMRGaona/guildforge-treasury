<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeInterface;
use Modules\Treasury\Application\DTOs\YearAccountsDTO;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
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
     * What they are and how they stand: label and value. Who closed them is not in it.
     *
     * @return list<array{string, string|DateTimeInterface}>
     */
    public static function facts(YearAccountsDTO $closing, ?TreasuryAnnualAccountsModel $kept): array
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
     * Expenses are below zero.
     *
     * @return list<array{line: string, amount: Money, categories: list<array{string, Money}>}>
     */
    public static function result(IncomeStatement $result): array
    {
        $signed = static fn (CategoryResult $category): Money => $category->type === CategoryType::Expense ? Money::zero()->minus($category->total()) : $category->total();
        $lines = [];

        foreach ($result->byLine() as $line => $amount) {
            $lines[] = [
                'line' => self::line(ModelLine::from($line)),
                'amount' => $amount,
                'categories' => array_values(array_map(
                    static fn (CategoryResult $category): array => [$category->name, $signed($category)],
                    array_filter($result->categories, static fn (CategoryResult $category): bool => $category->line->value === $line),
                )),
            ];
        }

        return $lines;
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
