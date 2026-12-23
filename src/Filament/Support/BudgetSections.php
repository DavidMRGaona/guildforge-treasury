<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Domain\Enums\BudgetStatus;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * What the pages of a fiscal year and of an activity show of their budget
 */
final class BudgetSections
{
    /**
     * The draft being prepared, while there is one
     */
    public static function draft(): Section
    {
        return Section::make(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): string => self::text('sections.draft', ['version' => (string) BudgetActions::draftOf($record)?->version]))
            ->description(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): string => self::text(match (true) {
                ! BudgetActions::takesChanges($record) => 'sections.draft_left',
                $record instanceof TreasuryActivityModel => 'sections.draft_activity',
                default => 'sections.draft_year',
            }))
            ->collapsible()
            ->visible(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): bool => BudgetActions::draftOf($record) instanceof TreasuryBudgetModel)
            ->schema([self::draftTable()]);
    }

    /**
     * What the draft says, or nothing when there is none any more
     */
    public static function draftTable(): View
    {
        return self::table(static function (TreasuryFiscalYearModel|TreasuryActivityModel $record): array {
            $draft = BudgetActions::draftOf($record)?->loadMissing('lines.category');

            return ['table' => $draft instanceof TreasuryBudgetModel ? BudgetTables::version($draft) : ['columns' => [], 'rows' => []]];
        });
    }

    /**
     * What was expected against what there has been
     *
     * @param  Closure(Model): array<string, mixed>  $data
     */
    public static function settlement(Closure $data): Section
    {
        return Section::make(self::text('sections.settlement'))
            ->description(static fn (TreasuryFiscalYearModel|TreasuryActivityModel $record): string => self::state($record))
            ->schema([self::table($data)]);
    }

    /**
     * «Sin presupuesto aprobado», or the version in force and when it was approved
     */
    public static function state(TreasuryFiscalYearModel|TreasuryActivityModel $record): string
    {
        $current = BudgetActions::currentOf($record);

        return match (true) {
            $current instanceof TreasuryBudgetModel => $record instanceof TreasuryActivityModel
                ? self::text('versions.'.BudgetStatus::Fixed->value, ['version' => (string) $current->version])
                : BudgetActions::title($current),
            $record instanceof TreasuryActivityModel => self::text('states.none_fixed'),
            default => self::text('states.none_approved'),
        };
    }

    /**
     * What there has been of an activity, year by year, while there is anything
     *
     * @param  Closure(TreasuryActivityModel): array<string, mixed>  $data
     */
    public static function years(Closure $data): Section
    {
        return Section::make(TreasuryTexts::text('activities.years'))
            ->description(TreasuryTexts::text('activities.years_description'))
            ->visible(static fn (TreasuryActivityModel $record): bool => $record->entries()->exists())
            ->schema([self::table($data)]);
    }

    /**
     * @param  Closure  $data  given the record of the page: what the view is told
     */
    private static function table(Closure $data): View
    {
        /** @var view-string $view */
        $view = 'treasury::filament.budget-table';

        return View::make($view)->viewData($data);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('budgets.'.$key, $replace);
    }
}
