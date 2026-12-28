<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\SettlementDTO;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Export\ExportSheet;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * The budget of a fiscal year or of an activity for a spreadsheet: what was expected against what
 * there has been, as its page tells it, and each of its versions. Expenses are above zero.
 */
final class BudgetExport
{
    private const array TYPES = [CategoryType::Income, CategoryType::Expense];

    public static function action(): Action
    {
        return ExportAction::make(
            'budget',
            TreasuryBudgetModel::class,
            static fn (object $livewire, ?Model $record): array => self::sheets(self::owner($record)),
            static fn (?Model $record): string => Str::limit(Str::slug(self::title(self::owner($record))), 100, ''),
            static fn (?Model $record): string => self::title(self::owner($record)),
        );
    }

    /**
     * @return non-empty-list<ExportSheet>
     */
    public static function sheets(TreasuryFiscalYearModel|TreasuryActivityModel $owner): array
    {
        $settlements = app(SettlementServiceInterface::class);
        // Read again: the page may have been open for long
        $budgets = $owner->unsetRelation('budgets')->loadMissing('budgets.lines.category')->budgets;

        return [
            self::settlement($owner instanceof TreasuryFiscalYearModel ? $settlements->ofYear($owner->id) : $settlements->ofActivity($owner->id)->total),
            ...array_values($budgets->map(self::version(...))->all()),
            new ExportSheet(self::text('sheets.about'), [], [
                [TreasuryTexts::text('exports.site'), app(SiteBrandingServiceInterface::class)->siteName()],
                [TreasuryTexts::text('exports.on'), app(TimezoneServiceInterface::class)->today()],
                [self::text($owner instanceof TreasuryFiscalYearModel ? 'owner.year' : 'owner.activity'), self::nameOf($owner)],
                [self::text('state'), BudgetSections::state($owner)],
                ...array_values($budgets->map(static fn (TreasuryBudgetModel $budget): array => [
                    self::sheetName($budget),
                    $budget->isDraft() ? TreasuryTexts::text('budgets.states.draft') : BudgetActions::title($budget),
                ])->all()),
            ]),
        ];
    }

    private static function settlement(SettlementDTO $settlement): ExportSheet
    {
        $difference = static fn (?Money $planned, Money $actual): ?Money => $planned instanceof Money ? $actual->minus($planned) : null;
        $isCompared = $settlement->budget instanceof Budget;
        $rows = $totals = [];

        foreach (self::TYPES as $type) {
            foreach ($settlement->of($type) as $line) {
                $rows[] = [$line->name, self::type($type), $line->planned, $line->actual, $isCompared ? $line->difference() : null];
            }

            $totals[] = [self::total($type->value), null, $settlement->planned($type), $settlement->actual($type), $difference($settlement->planned($type), $settlement->actual($type))];
        }

        $totals[] = [self::total('result'), null, $settlement->plannedResult(), $settlement->actualResult(), $difference($settlement->plannedResult(), $settlement->actualResult())];

        return new ExportSheet(self::text('sheets.settlement'), self::headers(['planned', 'actual', 'difference']), $rows, $totals);
    }

    private static function version(TreasuryBudgetModel $budget): ExportSheet
    {
        $rows = $totals = [];

        foreach (self::TYPES as $type) {
            foreach (BudgetTables::linesOf($budget, $type) as $line) {
                $rows[] = [$line->category_name ?? $line->category->name, self::type($type), Money::fromCents($line->amount_cents)];
            }

            $totals[] = [self::total($type->value), null, BudgetTables::planned($budget, $type)];
        }

        return new ExportSheet(self::sheetName($budget), self::headers(['planned']), $rows, [...$totals, [self::total('result'), null, BudgetTables::plannedResult($budget)]]);
    }

    /**
     * @param  list<string>  $amounts
     * @return list<string>
     */
    private static function headers(array $amounts): array
    {
        return [BudgetTables::categoryHeading(), self::text('type'), ...array_map(static fn (string $amount): string => TreasuryTexts::text('budgets.table.'.$amount), $amounts)];
    }

    private static function sheetName(TreasuryBudgetModel $budget): string
    {
        return $budget->isDraft() ? self::text('sheets.draft') : self::text('sheets.version', ['version' => (string) $budget->version]);
    }

    private static function title(TreasuryFiscalYearModel|TreasuryActivityModel $owner): string
    {
        return Str::ucfirst(self::text('file', ['name' => self::nameOf($owner)]));
    }

    private static function nameOf(TreasuryFiscalYearModel|TreasuryActivityModel $owner): string
    {
        return $owner instanceof TreasuryFiscalYearModel ? $owner->label : $owner->name;
    }

    private static function owner(?Model $record): TreasuryFiscalYearModel|TreasuryActivityModel
    {
        return $record instanceof TreasuryFiscalYearModel || $record instanceof TreasuryActivityModel ? $record : abort(404);
    }

    private static function type(CategoryType $type): string
    {
        return self::text('types.'.$type->value);
    }

    private static function total(string $of): string
    {
        return TreasuryTexts::text('budgets.table.totals.'.$of);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('exports.budget.'.$key, $replace);
    }
}
