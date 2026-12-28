<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Impersonation\ReadOnlyActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\YearAccountsDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\Accounts\CategoryResult;
use Modules\Treasury\Domain\ValueObjects\Accounts\CheckedBalance;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantOutcome;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Infrastructure\Export\ExportSheet;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * «Imprimir o exportar» the accounts of a year. All of it comes from ClosingServiceInterface::show(),
 * so it is what was closed. The workbook is to work with: it has the concepts of what is pending on a
 * sheet of their own. The CSV has only figures, one in each row.
 *
 * @phpstan-import-type Value from ExportSheet
 */
final class ClosingExport
{
    public const string PRINT = 'printAccounts';

    public static function menu(): ActionGroup
    {
        return ActionGroup::make([self::print(), self::export()])
            ->label(self::text('menu'))
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->button();
    }

    private static function print(): Action
    {
        return ReadOnlyActions::allow(Action::make(self::PRINT)
            ->label(self::text('print'))
            ->icon('heroicon-o-printer')
            ->authorize(static fn (): bool => Gate::allows('exportAny', TreasuryFiscalYearModel::class))
            ->visible(static fn (ViewClosing $livewire): bool => $livewire->isReadable())
            ->url(static fn (TreasuryFiscalYearModel $record): string => FiscalYearResource::getUrl('accounts-sheet', ['record' => $record]))
            ->openUrlInNewTab());
    }

    private static function export(): Action
    {
        return ExportAction::make(
            'closing',
            TreasuryFiscalYearModel::class,
            static function (object $livewire, ?Model $record, string $format): array {
                $year = self::year($record);
                $closing = app(ClosingServiceInterface::class)->show($year->id);

                return $format === ExportAction::CSV ? [self::figures($closing)] : self::sheets($closing, $year->annualAccounts()->first());
            },
            static fn (?Model $record): string => self::fileName(self::year($record)),
            // As the sheet to print is headed
            static fn (?Model $record): string => AnnualAccountsTexts::text('title', ['year' => self::year($record)->label]),
        )->visible(static fn (ViewClosing $livewire): bool => $livewire->isReadable());
    }

    /**
     * @return non-empty-list<ExportSheet>
     */
    public static function sheets(YearAccountsDTO $closing, ?TreasuryAnnualAccountsModel $kept): array
    {
        $report = $closing->report;

        return [
            new ExportSheet(self::text('sheets.about'), [], [
                [TreasuryTexts::text('exports.site'), app(SiteBrandingServiceInterface::class)->siteName()],
                [TreasuryTexts::text('exports.on'), app(TimezoneServiceInterface::class)->today()],
                [TreasuryTexts::text('years.fields.label'), $closing->accounts->year],
                ...AnnualAccountsTexts::facts($closing, $kept),
                [TreasuryTexts::text('budgets.fields.state'), AnnualAccountsTexts::budget($closing->accounts->budget)],
            ]),
            ...self::tables($closing->accounts),
            new ExportSheet(self::text('sheets.items'), [self::text('columns.section'), self::text('columns.concept'), self::text('columns.of_year'), self::amount()], array_map(
                static fn (BalanceItem $item): array => [AnnualAccountsTexts::text('sections.'.$item->section->value), $item->name, $item->detail, $item->amount],
                $closing->accounts->balance->items,
            )),
            new ExportSheet(self::text('sheets.report'), [], [
                ...array_map(static fn (string $paragraph): array => [$paragraph], preg_split('/\R+/u', $report->text ?? AnnualAccountsTexts::text('no_report'), -1, PREG_SPLIT_NO_EMPTY) ?: []),
                ...($report->inventoryValue instanceof Money ? [[TreasuryTexts::text('closing.report.inventory'), $report->inventoryValue, $report->inventoryReference]] : []),
            ]),
        ];
    }

    /**
     * Every figure of the tables in a row of its own: of which year and how it stands, so it says so
     * wherever it ends up, which table, of what, whether that is income or expense, which column and
     * how much
     */
    public static function figures(YearAccountsDTO $closing): ExportSheet
    {
        $rows = [];
        $standing = AnnualAccountsTexts::text('running.'.AnnualAccountsTexts::standing($closing->year));

        foreach (self::tables($closing->accounts) as $table) {
            $type = array_search(self::text('columns.type'), $table->headers, true);

            foreach ([...$table->rows, ...$table->totals] as $row) {
                foreach ($row as $column => $value) {
                    if ($value instanceof Money) {
                        $rows[] = [$closing->accounts->year, $standing, $table->name, $row[0], $type === false ? null : ($row[$type] ?? null), $table->headers[$column] ?? null, $value];
                    }
                }
            }
        }

        return new ExportSheet(self::text('sheets.figures'), array_map(static fn (string $column): string => self::text('columns.'.$column), ['year', 'standing', 'part', 'concept', 'type', 'figure', 'amount']), $rows);
    }

    /**
     * @return list<ExportSheet> those with figures, none with the concept of anything pending
     */
    private static function tables(AnnualAccounts $accounts): array
    {
        $result = $accounts->result;
        $balance = $accounts->balance;
        $side = static fn (bool $assets): array => [
            ...AnnualAccountsTexts::side($balance, $assets),
            [TreasuryTexts::text('closing.totals.'.($assets ? 'assets' : 'debts')), $assets ? $balance->assets() : $balance->debts()],
        ];
        $activities = [];

        foreach ($accounts->activities as $activity) {
            if ($activity->isOfYear()) {
                [$income, $expense] = [$activity->outcome->inYear(CategoryType::Income), $activity->outcome->inYear(CategoryType::Expense)];
                $activities[] = [$activity->name, $income, $expense, $income->minus($expense)];
            }
        }

        return [
            self::table('categories', ['category', 'type', 'line', 'book', 'adjustments', 'year'], array_map(static fn (CategoryResult $category): array => [
                $category->name, self::type($category->type), AnnualAccountsTexts::line($category->line), $category->book, $category->adjustments, $category->total(),
            ], $result->categories)),
            self::table('result', ['line', 'amount'], array_map(static fn (array $line): array => [$line['line'], $line['amount']], AnnualAccountsTexts::result($result)), [
                [TreasuryTexts::text('closing.totals.surplus'), $result->surplus()],
            ]),
            self::table('balance', ['section', 'amount'], [...$side(true), ...$side(false), ...AnnualAccountsTexts::own($balance)], [
                [TreasuryTexts::text('closing.totals.net_worth'), $balance->netWorth()],
            ]),
            self::table('budget', ['category', 'type', 'planned', 'actual', 'difference'], array_map(
                static fn (array $row): array => [$row['name'], $row['type'] instanceof CategoryType ? self::type($row['type']) : null, $row['planned'], $row['actual'], $row['difference']],
                AnnualAccountsTexts::budgetRows($accounts->budget),
            )),
            self::table('activities', ['activity', 'income', 'expense', 'result'], $activities),
            self::table('grants', ['grant', 'activity', 'status', 'granted', 'received', 'spent', 'repaid', 'grant_income', 'receivable', 'unspent'], array_map(static fn (GrantOutcome $grant): array => [
                $grant->label(), $grant->activity, TreasuryTexts::text('grants.statuses.'.$grant->status->value), $grant->granted, $grant->received, $grant->spent, $grant->repaid, $grant->income,
                $grant->position->isPositive() ? $grant->position : null,
                $grant->position->isNegative() ? Money::zero()->minus($grant->position) : null,
            ], $accounts->grants)),
            self::table('checks', ['account', 'book', 'real'], array_map(static fn (CheckedBalance $check): array => [$check->name, $check->book, $check->real], $accounts->checks)),
        ];
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<Value>>  $rows
     * @param  list<list<Value>>  $totals
     */
    private static function table(string $name, array $columns, array $rows, array $totals = []): ExportSheet
    {
        return new ExportSheet(self::text('sheets.'.$name), array_map(static fn (string $column): string => self::text('columns.'.$column), $columns), $rows, $totals);
    }

    /**
     * It says how they stand
     */
    private static function fileName(TreasuryFiscalYearModel $year): string
    {
        try {
            $standing = AnnualAccountsTexts::standing(app(ClosingServiceInterface::class)->show($year->id)->year);
        } catch (AnnualAccountsUnavailableException) {
            // Nothing is going to be written then
            $standing = AnnualAccountsTexts::APPROVED;
        }

        return Str::slug(self::text('file', ['year' => $year->label, 'standing' => self::text('files.'.$standing)]));
    }

    private static function year(?Model $record): TreasuryFiscalYearModel
    {
        return $record instanceof TreasuryFiscalYearModel ? $record : abort(404);
    }

    private static function type(CategoryType $type): string
    {
        return TreasuryTexts::text('exports.budget.types.'.$type->value);
    }

    private static function amount(): string
    {
        return self::text('columns.amount');
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('exports.closing.'.$key, $replace);
    }
}
