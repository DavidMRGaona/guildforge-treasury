<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\BaseResource;
use App\Filament\Support\PanelNavigationGroup;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\EditTreasuryBudgetDraft;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ListTreasuryBudgets;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ViewTreasuryBudget;
use Modules\Treasury\Filament\Support\BudgetActions;
use Modules\Treasury\Filament\Support\BudgetSections;
use Modules\Treasury\Filament\Support\BudgetTables;
use Modules\Treasury\Filament\Support\ClosingTables;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * «Asociación → Tesorería → Presupuestos»: the budget of each fiscal year, a row for every year with
 * all its versions behind it. Seen with any treasury permission; prepared with `treasury.manage` and
 * approved with `treasury.close` (TreasuryBudgetPolicy), always through BudgetServiceInterface.
 */
final class TreasuryBudgetResource extends BaseResource
{
    protected static ?string $model = TreasuryFiscalYearModel::class;

    /** The panel search finds the fiscal years in their own resource */
    protected static bool $isGloballySearchable = false;

    protected static ?string $recordTitleAttribute = 'label';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    /** Among the entries under «Tesorería» */
    protected static ?int $navigationSort = 54;

    protected static ?string $slug = 'presupuestos-de-tesoreria';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Association->getLabel();
    }

    public static function getNavigationParentItem(): string
    {
        return TreasuryEntryResource::getNavigationLabel();
    }

    public static function getNavigationLabel(): string
    {
        return self::text('navigation');
    }

    public static function getModelLabel(): string
    {
        return self::text('model.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return self::text('model.plural');
    }

    /**
     * A year has its budget from the start: nothing is created, edited or deleted here but its drafts
     */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', TreasuryBudgetModel::class);
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            BudgetSections::settlement(static fn (Model $record): array => ['table' => self::settlement((string) $record->getKey())]),
            BudgetSections::draft(),
        ]);
    }

    /**
     * With what the year was closed with; when that cannot be read, it says so in its place
     *
     * @return array<string, mixed>
     */
    private static function settlement(string $yearId): array
    {
        try {
            return BudgetTables::settlement(app(SettlementServiceInterface::class)->ofYear($yearId));
        } catch (AnnualAccountsUnavailableException) {
            return ClosingTables::unreadable();
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('label')
                    ->label(TreasuryTexts::text('years.fields.label'))
                    ->wrap(),

                TextColumn::make('budget')
                    ->label(self::text('fields.state'))
                    ->state(static fn (TreasuryFiscalYearModel $record): string => self::text(BudgetActions::currentOf($record) instanceof TreasuryBudgetModel ? 'states.approved' : 'states.none_approved'))
                    ->description(static fn (TreasuryFiscalYearModel $record): ?string => BudgetActions::draftOf($record) instanceof TreasuryBudgetModel ? self::text('states.draft') : null)
                    ->wrap(),

                TextColumn::make('assembly_on')
                    ->label(self::text('fields.assembly_on'))
                    ->state(static fn (TreasuryFiscalYearModel $record): ?string => BudgetActions::currentOf($record)?->assembly_on?->format('d/m/Y'))
                    ->placeholder('—')
                    ->visibleFrom('sm'),

                TextColumn::make('planned')
                    ->label(self::text('fields.planned_result'))
                    ->state(static function (TreasuryFiscalYearModel $record): ?string {
                        $current = BudgetActions::currentOf($record);

                        return $current instanceof TreasuryBudgetModel ? TreasuryTexts::signedMoney(BudgetTables::plannedResult($current)) : null;
                    })
                    ->color(static fn (TreasuryFiscalYearModel $record): string => TreasuryTexts::moneyColour(BudgetActions::currentOf($record) instanceof TreasuryBudgetModel ? BudgetTables::plannedResult(BudgetActions::currentOf($record)) : Money::zero()))
                    ->placeholder('—')
                    ->alignment(Alignment::End)
                    ->visibleFrom('md'),

                TextColumn::make('version')
                    ->label(self::text('fields.version'))
                    ->state(static fn (TreasuryFiscalYearModel $record): ?int => BudgetActions::currentOf($record)?->version)
                    ->placeholder('—')
                    ->alignCenter()
                    ->visibleFrom('xl'),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('budgets.lines.category'))
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    ViewAction::make(),
                ]),
            ])
            ->emptyStateHeading(TreasuryTexts::text('years.empty.heading'))
            ->emptyStateDescription(self::text('empty'))
            ->defaultSort('position', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTreasuryBudgets::route('/'),
            'view' => ViewTreasuryBudget::route('/{record}'),
            'draft' => EditTreasuryBudgetDraft::route('/{record}/borrador'),
        ];
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('budgets.'.$key);
    }
}
