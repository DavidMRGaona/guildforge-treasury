<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\StatementImportActions;
use Modules\Treasury\Filament\Support\StatementTexts;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;

/**
 * «Extractos importados»: each file, what it was of, and undoing it
 */
final class ManageStatementImports extends Page implements HasTable
{
    use HasKnowledgeGuideAction;
    use InteractsWithTable {
        bootedInteractsWithTable as private bootTable;
    }
    use KeepsToAPageWithRows;

    protected static string $resource = TreasuryStatementLineResource::class;

    public static function canAccess(array $parameters = []): bool
    {
        return Gate::allows('viewAny', TreasuryStatementImportModel::class);
    }

    public function getTitle(): string
    {
        return StatementTexts::text('imports.title');
    }

    public function getSubheading(): string
    {
        return StatementTexts::text('imports.subheading');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(TreasuryStatementImportModel::query()->with(['account', 'importer'])->withCount('lines'))
            ->modelLabel(StatementTexts::text('imports.model.singular'))
            ->pluralModelLabel(StatementTexts::text('imports.model.plural'))
            ->columns([
                TextColumn::make('period')
                    ->label(StatementTexts::text('imports.fields.period'))
                    ->state(static fn (TreasuryStatementImportModel $record): string => TreasuryTexts::period($record->from_on, $record->to_on))
                    // Where the account has no room for a column of its own
                    ->description(static fn (TreasuryStatementImportModel $record): HtmlString => new HtmlString('<span class="md:hidden">'.e($record->account->name).'</span>'))
                    ->wrap(),
                TextColumn::make('account')
                    ->label(StatementTexts::text('imports.fields.account'))
                    ->state(static fn (TreasuryStatementImportModel $record): string => $record->account->name)
                    ->wrap()
                    ->visibleFrom('md'),
                TextColumn::make('lines_count')
                    ->label(StatementTexts::text('imports.fields.lines'))
                    ->alignCenter(),
                TextColumn::make('closing')
                    ->label(StatementTexts::text('imports.fields.closing'))
                    ->state(static fn (TreasuryStatementImportModel $record): ?string => $record->closing_cents === null ? null : TreasuryTexts::money(Money::fromCents($record->closing_cents)))
                    ->placeholder('—')
                    ->alignment(Alignment::End)
                    ->visibleFrom('sm'),
                TextColumn::make('created_at')
                    ->label(StatementTexts::text('imports.fields.created_at'))
                    ->dateTime('d/m/Y H:i')
                    ->visibleFrom('xl'),
                TextColumn::make('imported_by')
                    ->label(StatementTexts::text('imports.fields.imported_by'))
                    ->state(static fn (TreasuryStatementImportModel $record): string => TreasuryTexts::person($record->importer))
                    ->wrap()
                    ->visibleFrom('2xl'),
                TextColumn::make('format')
                    ->label(StatementTexts::text('imports.fields.format'))
                    ->state(static fn (TreasuryStatementImportModel $record): string => StatementTexts::text('formats.'.$record->format))
                    ->visibleFrom('2xl'),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    StatementImportActions::undo(),
                ]),
            ])
            ->emptyStateHeading(StatementTexts::text('imports.empty.heading'))
            ->emptyStateDescription(StatementTexts::text('imports.empty.description'))
            ->defaultSort(static fn (Builder $query): Builder => $query->orderByDesc('to_on')->orderByDesc('id'));
    }

    /**
     * As TellsWhenRowIsGone, for a page whose table is its own
     */
    #[Unexposed]
    public function bootedInteractsWithTable(): void
    {
        $id = $this->mountedActions[0]['context']['recordKey'] ?? null;
        $this->bootTable();

        if (is_string($id) && $this->mountedActions === [] && $this->getTable()->getQuery()?->clone()->whereKey($id)->doesntExist() === true) {
            EntryActions::tell(StatementTexts::text('imports.gone'));
        }
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [ChangeHistory::statements(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.statements')])];
    }
}
