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
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\RecordLink;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\CreateTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\EditActivityBudgetDraft;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\EditTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ListTreasuryActivities;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ViewTreasuryActivity;
use Modules\Treasury\Filament\Support\ActivityActions;
use Modules\Treasury\Filament\Support\ActivityForm;
use Modules\Treasury\Filament\Support\BudgetActions;
use Modules\Treasury\Filament\Support\BudgetSections;
use Modules\Treasury\Filament\Support\BudgetTables;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\LinkedRecords;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

/**
 * «Asociación → Tesorería → Actividades»: what the association organizes and what each one costs.
 * Seen with any treasury permission, written with `treasury.manage` (TreasuryActivityPolicy),
 * always through ActivityServiceInterface.
 */
final class TreasuryActivityResource extends BaseResource
{
    protected static ?string $model = TreasuryActivityModel::class;

    protected static ?string $recordTitleAttribute = 'name';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-flag';

    /** Among the entries under «Tesorería» */
    protected static ?int $navigationSort = 52;

    protected static ?string $slug = 'actividades-de-tesoreria';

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
     * The panel search leads to the activity itself, archived or not
     */
    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return self::canView($record) ? self::getUrl('view', ['record' => $record]) : null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(ActivityForm::sections());
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make()
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    TextEntry::make('name')
                        ->label(self::text('fields.name')),
                    TextEntry::make('days')
                        ->label(self::text('fields.days'))
                        ->state(self::days(...))
                        ->placeholder('—'),
                    TextEntry::make('state')
                        ->label(self::text('fields.state'))
                        ->badge()
                        ->color('gray')
                        ->state(static fn (TreasuryActivityModel $record): string => self::text($record->isArchived() ? 'states.archived' : 'states.active')),
                    TextEntry::make('link')
                        ->label(LinkedRecords::text('title'))
                        ->state(static fn (TreasuryActivityModel $record): ?string => self::link($record) instanceof RecordLink ? LinkedRecords::describe(self::link($record)) : null)
                        ->url(static fn (TreasuryActivityModel $record): ?string => LinkedRecords::find($record->link_type, $record->link_id)?->panelUrl)
                        ->placeholder('—'),
                    TextEntry::make('grants')
                        ->label(TreasuryTexts::text('grants.navigation'))
                        ->visible(static fn (TreasuryActivityModel $record): bool => $record->grants->isNotEmpty())
                        ->state(static fn (TreasuryActivityModel $record): HtmlString => new HtmlString($record->grants
                            ->map(static fn (TreasuryGrantModel $grant): string => '<a class="fi-link underline" href="'.e(TreasuryGrantResource::getUrl('view', ['record' => $grant])).'">'.e($grant->label()).'</a>')
                            ->implode('<br>')))
                        ->columnSpanFull(),
                    TextEntry::make('description')
                        ->label(self::text('fields.description'))
                        ->visible(static fn (TreasuryActivityModel $record): bool => $record->description !== null)
                        ->columnSpanFull(),
                ]),

            BudgetSections::settlement(static function (Model $record): array {
                $settlement = app(SettlementServiceInterface::class)->ofActivity((string) $record->getKey());

                return ['table' => BudgetTables::settlement($settlement->total, $settlement->years)];
            }),
            BudgetSections::years(static fn (TreasuryActivityModel $record): array => ['table' => BudgetTables::years(app(SettlementServiceInterface::class)->ofActivity($record->id)->years)]),
            BudgetSections::draft(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(self::text('fields.name'))
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('days')
                    ->label(self::text('fields.days'))
                    ->state(self::days(...))
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('sm'),

                TextColumn::make('budget')
                    ->label(self::text('fields.budget'))
                    ->state(static fn (TreasuryActivityModel $record): ?string => match (true) {
                        BudgetActions::currentOf($record) instanceof TreasuryBudgetModel => TreasuryTexts::text('budgets.states.fixed'),
                        BudgetActions::draftOf($record) instanceof TreasuryBudgetModel => TreasuryTexts::text('budgets.states.draft'),
                        default => null,
                    })
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('income')
                    ->label(self::text('fields.income'))
                    ->state(self::income(...))
                    ->alignment(Alignment::End)
                    ->visibleFrom('xl'),

                TextColumn::make('expenses')
                    ->label(self::text('fields.expenses'))
                    ->state(self::expenses(...))
                    ->alignment(Alignment::End)
                    ->visibleFrom('xl'),

                TextColumn::make('result')
                    ->label(self::text('fields.result'))
                    ->state(static fn (TreasuryActivityModel $record): string => TreasuryTexts::signedMoney(self::result($record)))
                    ->color(static fn (TreasuryActivityModel $record): string => TreasuryTexts::moneyColour(self::result($record)))
                    ->alignment(Alignment::End),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('budgets')->withExists(TreasuryActivityModel::USES)->withSum([
                'entries as income_cents' => static fn (Builder $entries): Builder => $entries->where('kind', EntryKind::Income->value),
                'entries as expense_cents' => static fn (Builder $entries): Builder => $entries->where('kind', EntryKind::Expense->value),
            ], 'effect_cents'))
            ->filters([
                SelectFilter::make('is_archived')
                    // The dialog of a row stays open when somebody archives it meanwhile
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('fields.state'))
                    ->options(['0' => self::text('states.active_plural'), '1' => self::text('states.archived_plural')])
                    ->default('0'),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    ViewAction::make(),
                    EditAction::make(),
                    ActivityActions::archive(),
                    ActivityActions::recover(),
                    ChangeHistory::activity(),
                    ActivityActions::delete(),
                ]),
            ])
            ->emptyStateHeading(self::text('empty.heading'))
            ->emptyStateDescription(self::text('empty.description'))
            // Those with no day yet are the ones being prepared, so they go first
            ->defaultSort(static fn (Builder $query): Builder => $query->orderByRaw('case when coalesce(starts_on, ends_on) is null then 0 else 1 end')->orderByRaw('coalesce(starts_on, ends_on) desc')->orderBy('name'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTreasuryActivities::route('/'),
            'create' => CreateTreasuryActivity::route('/create'),
            'view' => ViewTreasuryActivity::route('/{record}'),
            'edit' => EditTreasuryActivity::route('/{record}/edit'),
            'budget-draft' => EditActivityBudgetDraft::route('/{record}/presupuesto'),
        ];
    }

    /**
     * «Del 5 al 7»: both days, the only one there is, or none
     */
    private static function days(TreasuryActivityModel $record): ?string
    {
        [$from, $to] = [$record->starts_on, $record->ends_on];

        return match (true) {
            $from === null && $to === null => null,
            $from === null => self::text('days.until', ['day' => $to->format('d/m/Y')]),
            $to === null => self::text('days.from', ['day' => $from->format('d/m/Y')]),
            $from->equalTo($to) => $from->format('d/m/Y'),
            default => TreasuryTexts::period($from, $to),
        };
    }

    private static function link(TreasuryActivityModel $record): ?RecordLink
    {
        return $record->link_type === null || $record->link_id === null ? null : new RecordLink($record->link_type, $record->link_id);
    }

    private static function income(TreasuryActivityModel $record): string
    {
        return TreasuryTexts::money(self::sum($record, EntryKind::Income));
    }

    private static function expenses(TreasuryActivityModel $record): string
    {
        return TreasuryTexts::money(Money::zero()->minus(self::sum($record, EntryKind::Expense)));
    }

    private static function result(TreasuryActivityModel $record): Money
    {
        return self::sum($record, EntryKind::Income)->plus(self::sum($record, EntryKind::Expense));
    }

    /**
     * What its entries of a kind add up to: of a row, as its query worked it out
     */
    private static function sum(TreasuryActivityModel $record, EntryKind $kind): Money
    {
        $column = $kind->value.'_cents';
        $cents = $record->hasAttribute($column) ? $record->getAttribute($column) : $record->entries()->where('kind', $kind->value)->sum('effect_cents');

        return Money::fromCents(is_numeric($cents) ? (int) $cents : 0);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('activities.'.$key, $replace);
    }
}
