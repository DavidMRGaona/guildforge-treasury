<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\BaseResource;
use App\Filament\Support\PanelNavigationGroup;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ListStatementLines;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ManageStatementImports;
use Modules\Treasury\Filament\Support\StatementLineActions;
use Modules\Treasury\Filament\Support\StatementMatchActions;
use Modules\Treasury\Filament\Support\StatementTexts;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;

/**
 * «Asociación → Tesorería → Extractos»: what the bank says, line by line, until somebody deals with
 * each. Only for whoever writes the ledger (TreasuryStatementLinePolicy), always through
 * StatementImportServiceInterface, StatementLineServiceInterface and StatementMatchServiceInterface.
 */
final class TreasuryStatementLineResource extends BaseResource
{
    protected static ?string $model = TreasuryStatementLineModel::class;

    /** What the bank writes names people: it is only looked for here */
    protected static bool $isGloballySearchable = false;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    /** Among the entries under «Tesorería» */
    protected static ?int $navigationSort = 58;

    protected static ?string $slug = 'extractos-de-tesoreria';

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
        return StatementTexts::text('navigation');
    }

    public static function getModelLabel(): string
    {
        return StatementTexts::text('model.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return StatementTexts::text('model.plural');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('occurred_on')
                    ->label(StatementTexts::text('fields.occurred_on'))
                    ->date('d/m/Y')
                    ->sortable()
                    ->visibleFrom('sm'),

                TextColumn::make('text')
                    ->label(StatementTexts::text('fields.text'))
                    // Not as a placeholder, which is drawn without what goes below it
                    ->state(static fn (TreasuryStatementLineModel $record): string => $record->text ?? StatementTexts::text('no_text'))
                    // On phones the day goes here: its column would push the actions out
                    ->description(static fn (TreasuryStatementLineModel $record, ListStatementLines $livewire): HtmlString => new HtmlString(
                        '<span class="sm:hidden">'.$record->occurred_on->format('d/m/Y').'</span>'
                        .(($ledger = $livewire->ledgerOf($record)) === null ? '' : '<span class="block">'.e($ledger).'</span>')
                        .implode('', array_map(static fn (string $mark): string => '<span class="block" style="font-weight: 600">'.e($mark).'</span>', $livewire->marksOf($record))),
                    ))
                    ->searchable()
                    ->wrap()
                    ->extraAttributes(['style' => 'overflow-wrap: anywhere']),

                TextColumn::make('account')
                    ->label(StatementTexts::text('fields.account'))
                    ->state(static fn (TreasuryStatementLineModel $record): string => $record->account->name)
                    ->wrap()
                    ->visibleFrom('xl'),

                TextColumn::make('value_on')
                    ->label(StatementTexts::text('fields.value_on'))
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->visibleFrom('2xl'),

                TextColumn::make('balance')
                    ->label(StatementTexts::text('fields.balance'))
                    ->state(static fn (TreasuryStatementLineModel $record): ?string => $record->balance_cents === null ? null : TreasuryTexts::money(Money::fromCents($record->balance_cents)))
                    ->placeholder('—')
                    ->alignment(Alignment::End)
                    ->visibleFrom('2xl'),

                TextColumn::make('amount')
                    ->label(StatementTexts::text('fields.amount'))
                    ->state(static fn (TreasuryStatementLineModel $record): string => TreasuryTexts::signedMoney(Money::fromCents($record->amount_cents)))
                    ->color(static fn (TreasuryStatementLineModel $record): string => TreasuryTexts::moneyColour(Money::fromCents($record->amount_cents)))
                    ->alignment(Alignment::End),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query
                ->select('treasury_statement_lines.*')
                ->selectSub(TreasuryStatementLineModel::matchedCents(), 'matched_cents')
                ->with(['account', 'repeated', 'matches.entry']))
            ->filters([
                SelectFilter::make('account_id')
                    ->excludeWhenResolvingRecord()
                    ->label(StatementTexts::text('filters.account'))
                    ->options(static fn (): array => TreasuryAccountModel::query()->whereHas('statementImports')->orderBy('sort')->pluck('name', 'id')->all()),

                SelectFilter::make('notice')
                    ->excludeWhenResolvingRecord()
                    ->label(StatementTexts::text('filters.notice'))
                    ->options([
                        'suggested' => StatementTexts::text('filters.notices.suggested'),
                        'doubtful' => StatementTexts::text('filters.notices.doubtful'),
                    ])
                    ->query(static fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'suggested' => $query->whereKey(app(StatementMatchServiceInterface::class)->suggested()),
                        'doubtful' => $query->whereNotNull('repeats_line_id'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    StatementMatchActions::match(),
                    StatementMatchActions::enter(),
                    StatementMatchActions::undo(),
                    StatementLineActions::discard(),
                    StatementLineActions::recover(),
                ]),
            ])
            ->toolbarActions([
                // In one menu: side by side they are wider than a phone
                BulkActionGroup::make([
                    StatementMatchActions::acceptMany(),
                    StatementMatchActions::enterMany(),
                    StatementLineActions::discardMany(),
                    StatementLineActions::recoverMany(),
                ]),
            ])
            ->emptyStateHeading(StatementTexts::text('empty.heading'))
            ->emptyStateDescription(StatementTexts::text('empty.description'))
            ->defaultSort(static fn (Builder $query): Builder => $query->orderByDesc('occurred_on')->orderByDesc('import_id')->orderByDesc('position'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStatementLines::route('/'),
            'imports' => ManageStatementImports::route('/importaciones'),
        ];
    }
}
