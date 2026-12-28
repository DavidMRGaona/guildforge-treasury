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
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\CreateTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\EditTreasuryGrant;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ListTreasuryGrants;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\PrintGrantAccount;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ViewTreasuryGrant;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\GrantActions;
use Modules\Treasury\Filament\Support\GrantBeforeTexts;
use Modules\Treasury\Filament\Support\GrantForm;
use Modules\Treasury\Filament\Support\GrantNotices;
use Modules\Treasury\Filament\Support\GrantSums;
use Modules\Treasury\Filament\Support\GrantTables;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * «Asociación → Tesorería → Subvenciones»: what is asked for and given, and what has been done with
 * it. Seen with any treasury permission, written with `treasury.manage` (TreasuryGrantPolicy),
 * always through GrantServiceInterface.
 */
final class TreasuryGrantResource extends BaseResource
{
    protected static ?string $model = TreasuryGrantModel::class;

    protected static ?string $recordTitleAttribute = 'reference';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-currency-euro';

    /** Among the entries under «Tesorería» */
    protected static ?int $navigationSort = 56;

    protected static ?string $slug = 'subvenciones-de-tesoreria';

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

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof TreasuryGrantModel ? $record->label() : parent::getRecordTitle($record);
    }

    /**
     * @return array<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['reference', 'granter'];
    }

    /**
     * The panel search leads to the grant itself, whatever its status
     */
    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return self::canView($record) ? self::getUrl('view', ['record' => $record]) : null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(GrantForm::sections());
    }

    public static function infolist(Schema $schema): Schema
    {
        /** @var view-string $amounts */
        $amounts = 'treasury::filament.budget-table';

        return $schema->columns(1)->components([
            Callout::make(self::text('publicity.title'))
                ->description(self::text('publicity.text'))
                ->info()
                ->visible(static fn (TreasuryGrantModel $record): bool => $record->status === GrantStatus::Granted->value),

            GrantNotices::section(),

            Section::make()
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    TextEntry::make('granter')
                        ->label(self::text('fields.granter')),
                    TextEntry::make('reference')
                        ->label(self::text('fields.reference')),
                    TextEntry::make('activity')
                        ->label(self::text('fields.activity'))
                        ->state(static fn (TreasuryGrantModel $record): string => $record->activity->name)
                        ->url(static fn (TreasuryGrantModel $record): string => TreasuryActivityResource::getUrl('view', ['record' => $record->activity_id])),
                    TextEntry::make('status')
                        ->label(self::text('fields.status'))
                        ->badge()
                        ->color(static fn (TreasuryGrantModel $record): string => GrantActions::statusColour($record->status))
                        ->state(self::status(...)),
                    self::day('granted_on'),
                    self::day('runs_from'),
                    self::day('runs_until'),
                    self::day('justify_by'),
                    TextEntry::make('purpose')
                        ->label(self::text('fields.purpose'))
                        ->visible(static fn (TreasuryGrantModel $record): bool => $record->purpose !== null)
                        ->columnSpanFull(),
                ]),

            Section::make(self::text('sections.figures'))
                ->columns(['default' => 2, 'md' => 4])
                ->schema([
                    self::money('requested', static fn (TreasuryGrantModel $record): ?Money => $record->requested_cents === null ? null : Money::fromCents($record->requested_cents)),
                    self::money('granted', static fn (TreasuryGrantModel $record): ?Money => $record->granted()),
                    self::money('received', static fn (TreasuryGrantModel $record): Money => GrantSums::of($record)->received)
                        ->helperText(static fn (TreasuryGrantModel $record): ?string => self::before($record->received_before_cents)),
                    self::money('pending', static fn (TreasuryGrantModel $record): ?Money => GrantSums::of($record)->pending()),
                    self::money('spent', static fn (TreasuryGrantModel $record): Money => GrantSums::of($record)->spent)
                        ->helperText(static fn (TreasuryGrantModel $record): ?string => self::before($record->spent_before_cents)),
                    self::money('repaid', static fn (TreasuryGrantModel $record): Money => GrantSums::of($record)->repaid),
                    self::money('left', static fn (TreasuryGrantModel $record): Money => GrantSums::of($record)->left())
                        ->helperText(static fn (TreasuryGrantModel $record): string => self::text($record->status === GrantStatus::Closed->value ? 'helpers.left_closed' : 'helpers.left')),
                    self::ofTheOpening('opening_pendings', isReceivable: true),
                    self::ofTheOpening('opening_to_pay', isReceivable: false),
                ]),

            Section::make(self::text('sections.entries'))
                ->description(static fn (TreasuryGrantModel $record): ?string => GrantTables::hasShares($record) ? null : self::text('shares.none'))
                ->schema([
                    View::make($amounts)
                        ->visible(GrantTables::hasShares(...))
                        ->viewData(static fn (TreasuryGrantModel $record): array => ['table' => GrantTables::shares($record)]),
                ]),

            Section::make(self::text('sections.justification'))
                ->schema([
                    self::longText('report')
                        ->placeholder(self::text('no_report')),
                    self::longText('notes')
                        ->visible(static fn (TreasuryGrantModel $record): bool => $record->notes !== null),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label(self::text('fields.grant'))
                    ->state(static fn (TreasuryGrantModel $record): string => $record->granter)
                    ->description(static fn (TreasuryGrantModel $record): HtmlString => new HtmlString(
                        '<span class="block">'.e($record->reference).'</span>'
                        // Where the status has no room for a column of its own
                        .'<span class="block sm:hidden">'.e(self::status($record)).'</span>',
                    ))
                    ->searchable(['granter', 'reference'])
                    ->sortable(['granter', 'reference'])
                    ->wrap(),
                TextColumn::make('status')
                    ->label(self::text('fields.status'))
                    ->badge()
                    ->color(static fn (TreasuryGrantModel $record): string => GrantActions::statusColour($record->status))
                    ->state(self::status(...))
                    ->visibleFrom('sm'),
                TextColumn::make('activity')
                    ->label(self::text('fields.activity'))
                    ->state(static fn (TreasuryGrantModel $record): string => $record->activity->name)
                    ->wrap()
                    ->visibleFrom('2xl'),
                TextColumn::make('justify_by')
                    ->label(self::text('fields.justify_by_short'))
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('received')
                    ->label(self::text('fields.received'))
                    ->state(static fn (TreasuryGrantModel $record, HasTable $livewire): string => TreasuryTexts::money(GrantSums::of($record, $livewire)->received))
                    ->alignment(Alignment::End)
                    ->visibleFrom('xl'),
                TextColumn::make('left')
                    ->label(self::text('fields.left'))
                    ->state(static fn (TreasuryGrantModel $record, HasTable $livewire): string => TreasuryTexts::money(GrantSums::of($record, $livewire)->left()))
                    ->alignment(Alignment::End)
                    ->visibleFrom('xl'),
                TextColumn::make('granted')
                    ->label(self::text('fields.granted'))
                    ->state(static fn (TreasuryGrantModel $record): ?string => $record->granted() instanceof Money ? TreasuryTexts::money($record->granted()) : null)
                    ->placeholder('—')
                    ->alignment(Alignment::End),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('activity')->withExists(TreasuryGrantModel::USES))
            ->filters([
                SelectFilter::make('status')
                    // The dialog of a row stays open when somebody takes it out of the filter meanwhile
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('fields.status'))
                    ->options(TreasuryTexts::options('grants.statuses', GrantStatus::cases()))
                    ->multiple(),
                SelectFilter::make('activity_id')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('fields.activity'))
                    ->options(static fn (): array => TreasuryActivityModel::query()->whereHas('grants')->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    ViewAction::make(),
                    EditAction::make(),
                    ChangeHistory::grant(),
                    GrantActions::delete(),
                ]),
            ])
            ->emptyStateHeading(self::text('empty.heading'))
            ->emptyStateDescription(self::text('empty.description'))
            // Those still going on first, and among them the ones to justify sooner
            ->defaultSort(static fn (Builder $query): Builder => $query
                ->orderByRaw('case when status in (?, ?) then 1 else 0 end', array_map(static fn (GrantStatus $status): string => $status->value, GrantStatus::over()))
                ->orderByRaw('case when justify_by is null then 1 else 0 end')
                ->orderBy('justify_by')
                ->orderBy('granter')
                ->orderBy('reference'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTreasuryGrants::route('/'),
            'create' => CreateTreasuryGrant::route('/create'),
            'view' => ViewTreasuryGrant::route('/{record}'),
            'edit' => EditTreasuryGrant::route('/{record}/edit'),
            'account' => PrintGrantAccount::route('/{record}/cuenta-justificativa'),
        ];
    }

    /**
     * What of the opening is money of it, still to come or left without spending
     */
    private static function ofTheOpening(string $name, bool $isReceivable): TextEntry
    {
        $pendings = static fn (TreasuryGrantModel $record): array => array_values($record->openingPendings
            ->filter(static fn (TreasuryPendingModel $pending): bool => $pending->isReceivable() === $isReceivable)
            ->map(GrantBeforeTexts::pending(...))
            ->all());

        return TextEntry::make($name)
            ->label(self::text('fields.'.$name))
            ->state($pendings)
            ->listWithLineBreaks()
            ->visible(static fn (TreasuryGrantModel $record): bool => $pendings($record) !== [])
            ->columnSpanFull();
    }

    /**
     * How much of a figure is of before the first fiscal year
     */
    private static function before(?int $cents): ?string
    {
        return $cents === null ? null : GrantBeforeTexts::text('included', Money::fromCents($cents));
    }

    private static function status(TreasuryGrantModel $record): string
    {
        return self::text('statuses.'.$record->status);
    }

    private static function day(string $name): TextEntry
    {
        return TextEntry::make($name)
            ->label(self::text('fields.'.$name))
            ->date('d/m/Y')
            ->placeholder('—');
    }

    /**
     * @param  \Closure(TreasuryGrantModel): ?Money  $amount
     */
    private static function money(string $name, \Closure $amount): TextEntry
    {
        return TextEntry::make($name)
            ->label(self::text('fields.'.$name))
            ->state(static function (TreasuryGrantModel $record) use ($amount): ?string {
                $money = $amount($record);

                return $money instanceof Money ? TreasuryTexts::money($money) : null;
            })
            ->placeholder('—');
    }

    /**
     * With the lines it was written in
     */
    private static function longText(string $name): TextEntry
    {
        return TextEntry::make($name)
            ->label(self::text('fields.'.$name))
            ->state(static fn (TreasuryGrantModel $record): ?HtmlString => is_string($record->getAttribute($name)) ? new HtmlString(nl2br(e($record->getAttribute($name)))) : null)
            ->extraAttributes(['style' => 'overflow-wrap: anywhere']);
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('grants.'.$key);
    }
}
