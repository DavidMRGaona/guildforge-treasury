<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\BaseResource;
use App\Filament\Support\PanelNavigationGroup;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\CreateTreasuryPending;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\EditTreasuryPending;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\ListTreasuryPendings;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages\ViewTreasuryPending;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\PendingActions;
use Modules\Treasury\Filament\Support\PendingForm;
use Modules\Treasury\Filament\Support\PendingTables;
use Modules\Treasury\Filament\Support\SettleFields;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * «Asociación → Tesorería → Pendientes»: what each year leaves to collect and to pay, and what became
 * of it. Seen with any treasury permission and written with `treasury.manage` (TreasuryPendingPolicy),
 * always through PendingServiceInterface and EntryServiceInterface.
 */
final class TreasuryPendingResource extends BaseResource
{
    /** What the list shows first: what is still to be collected or paid */
    private const string LEFT = 'left';

    protected static ?string $model = TreasuryPendingModel::class;

    protected static ?string $recordTitleAttribute = 'concept';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    /** Among the entries under «Tesorería», before the fiscal years */
    protected static ?int $navigationSort = 58;

    protected static ?string $slug = 'pendientes-de-tesoreria';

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
     * There is a year to leave it: one that is open
     */
    public static function canCreate(): bool
    {
        return parent::canCreate() && app(FiscalYearRepositoryInterface::class)->oldestOpen() !== null;
    }

    /**
     * The panel search leads to what became of it, whether it may still be changed or not
     */
    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return self::canView($record) ? self::getUrl('view', ['record' => $record]) : null;
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return $record instanceof TreasuryPendingModel
            ? [self::text('fields.year') => SettleFields::yearOf($record), self::text('fields.left') => TreasuryTexts::money($record->left())]
            : [];
    }

    /**
     * @return Builder<TreasuryPendingModel>
     */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return TreasuryPendingModel::query()->forPanel()->with('fiscalYear');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(PendingForm::sections());
    }

    public static function infolist(Schema $schema): Schema
    {
        /** @var view-string $amounts */
        $amounts = 'treasury::filament.budget-table';

        return $schema->columns(1)->components([
            Callout::make(self::text('opening_notice'))
                ->info()
                ->visible(static fn (TreasuryPendingModel $record): bool => $record->isOfOpening()),

            Section::make()
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    TextEntry::make('direction')
                        ->label(self::text('fields.direction'))
                        ->badge()
                        ->color(self::colour(...))
                        ->state(self::direction(...)),
                    TextEntry::make('year')
                        ->label(self::text('fields.year'))
                        ->state(SettleFields::yearOf(...)),
                    TextEntry::make('category')
                        ->label(self::text('fields.category'))
                        ->state(static fn (TreasuryPendingModel $record): ?string => $record->category?->name)
                        ->placeholder('—'),
                    TextEntry::make('activity')
                        ->label(self::text('fields.activity'))
                        ->visible(static fn (TreasuryPendingModel $record): bool => $record->activity !== null)
                        ->state(static fn (TreasuryPendingModel $record): ?string => $record->activity?->name)
                        ->url(static fn (TreasuryPendingModel $record): ?string => $record->activity_id === null ? null : TreasuryActivityResource::getUrl('view', ['record' => $record->activity_id])),
                    TextEntry::make('grant')
                        ->label(self::text('fields.grant'))
                        ->visible(static fn (TreasuryPendingModel $record): bool => $record->grant !== null)
                        ->state(static fn (TreasuryPendingModel $record): ?string => $record->grant?->label())
                        ->url(static fn (TreasuryPendingModel $record): ?string => $record->grant_id === null ? null : TreasuryGrantResource::getUrl('view', ['record' => $record->grant_id])),
                ]),

            Section::make(self::text('movements.title'))
                ->schema([
                    View::make($amounts)
                        ->viewData(static fn (TreasuryPendingModel $record): array => ['table' => PendingTables::movements($record)]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('concept')
                    ->label(self::text('fields.concept'))
                    // Where the direction and the year have no room for a column of their own
                    ->description(static fn (TreasuryPendingModel $record): HtmlString => new HtmlString(
                        '<span class="block sm:hidden">'.e(self::direction($record)).'</span>'
                        .'<span class="block md:hidden">'.e(SettleFields::yearOf($record)).'</span>',
                    ))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('direction')
                    ->label(self::text('fields.direction'))
                    ->badge()
                    ->color(self::colour(...))
                    ->state(self::direction(...))
                    ->visibleFrom('sm'),
                TextColumn::make('year')
                    ->label(self::text('fields.year'))
                    ->state(SettleFields::yearOf(...))
                    ->visibleFrom('md'),
                TextColumn::make('category')
                    ->label(self::text('fields.category'))
                    ->state(static fn (TreasuryPendingModel $record): ?string => $record->category?->name)
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('xl'),
                TextColumn::make('amount')
                    ->label(self::text('fields.amount'))
                    ->state(static fn (TreasuryPendingModel $record): string => TreasuryTexts::money(Money::fromCents($record->amount_cents)))
                    ->alignment(Alignment::End)
                    ->visibleFrom('xl'),
                TextColumn::make('left')
                    ->label(self::text('fields.left'))
                    ->state(static fn (TreasuryPendingModel $record): string => TreasuryTexts::money($record->left()))
                    ->alignment(Alignment::End),
            ])
            ->modifyQueryUsing(self::shown(...))
            ->filters([
                SelectFilter::make('situation')
                    // On every filter: the dialog of a row stays open when a change takes it out of them meanwhile
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('filters.situation'))
                    ->options([self::LEFT => self::text('filters.left'), 'settled' => self::text('filters.settled')])
                    ->default(self::LEFT)
                    ->query(static fn (Builder $query, array $data): Builder => self::inSituation($query, $data['value'] ?? null)),
                SelectFilter::make('direction')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('fields.direction'))
                    ->options(TreasuryTexts::options('opening.directions', PendingDirection::cases())),
                SelectFilter::make('fiscal_year_id')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('fields.year'))
                    ->options(static fn (): array => TreasuryFiscalYearModel::query()->orderByDesc('position')->pluck('label', 'id')->all()),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    ViewAction::make(),
                    EditAction::make(),
                    PendingActions::settle(),
                    PendingActions::writeOff(),
                    PendingActions::undoWriteOff(),
                    ChangeHistory::pending(),
                    PendingActions::delete(),
                ]),
            ])
            ->emptyStateHeading(self::text('empty.heading'))
            ->emptyStateDescription(self::text('empty.description'))
            ->defaultSort(static fn (Builder $query): Builder => $query
                ->orderByDesc(TreasuryFiscalYearModel::query()->select('position')->whereColumn('treasury_fiscal_years.id', 'treasury_pendings.fiscal_year_id'))
                ->orderBy('treasury_pendings.concept')
                ->orderBy('treasury_pendings.id'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTreasuryPendings::route('/'),
            'create' => CreateTreasuryPending::route('/create'),
            'view' => ViewTreasuryPending::route('/{record}'),
            'edit' => EditTreasuryPending::route('/{record}/edit'),
        ];
    }

    /**
     * @param  Builder<TreasuryPendingModel>  $query
     * @return Builder<TreasuryPendingModel>
     */
    private static function shown(Builder $query): Builder
    {
        return $query->forPanel()->with(['fiscalYear', 'category']);
    }

    /**
     * @param  Builder<TreasuryPendingModel>  $query
     * @return Builder<TreasuryPendingModel>
     */
    private static function inSituation(Builder $query, mixed $situation): Builder
    {
        return match ($situation) {
            self::LEFT => $query->outstanding(),
            'settled' => $query->whereNotIn('treasury_pendings.id', TreasuryPendingModel::query()->outstanding()->select('treasury_pendings.id')),
            default => $query,
        };
    }

    private static function direction(TreasuryPendingModel $record): string
    {
        return TreasuryTexts::text('opening.directions.'.$record->direction);
    }

    private static function colour(TreasuryPendingModel $record): string
    {
        return $record->isReceivable() ? 'success' : 'warning';
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('pendings.'.$key);
    }
}
