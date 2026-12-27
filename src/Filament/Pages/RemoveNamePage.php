<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Pages;

use App\Application\PersonalData\Services\PersonalDataRequestsInterface;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Filament\Concerns\SafeModuleNavigation;
use App\Filament\Support\PanelNavigationGroup;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\NameRemovalInterface;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\Exceptions\NameRemovalRefusedException;
use Modules\Treasury\Domain\ValueObjects\SearchedName;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\NameMatches;

/**
 * «Quitar un nombre» (treasury#13): for whoever answers somebody about their personal data. It looks
 * for a name in every text of the treasury and takes it out of the ones chosen, also out of accounts
 * already approved, so only the administration has it.
 *
 * @property Schema $form
 */
final class RemoveNamePage extends Page implements HasTable
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithTable;
    use KeepsToAPageWithRows;
    use SafeModuleNavigation;

    public const string REMOVE = 'removeName';

    public const string PLACE = 'place';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-minus';

    /** Among the entries under «Tesorería», the last one but the fiscal years */
    protected static ?int $navigationSort = 59;

    protected static ?string $slug = 'quitar-un-nombre';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** What the table shows the texts of, whatever is being typed */
    #[Locked]
    public ?string $searched = null;

    /** @var list<NameMatchDTO>|null looked for once per request */
    private ?array $matches = null;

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

    public function getTitle(): string
    {
        return self::text('title');
    }

    public function getSubheading(): string
    {
        return self::text('subheading');
    }

    public static function canAccess(): bool
    {
        return self::userCan(PersonalDataRequestsInterface::PERMISSION);
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                TextInput::make('name')
                    ->label(self::text('field'))
                    ->helperText(self::text('field_help'))
                    ->maxLength(SearchedName::MAX_LENGTH)
                    ->autocomplete(false)
                    ->required(),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make(self::text('nobody_warns.title'))->description(self::text('nobody_warns.text'))->info(),
            Callout::make(self::text('before.title'))->description(self::text('before.text'))->warning(),
            Form::make([EmbeddedSchema::make('form')])
                ->livewireSubmitHandler('search')
                ->footer([Actions::make([Action::make('search')->label(self::text('search'))->icon('heroicon-o-magnifying-glass')->submit('search')])]),
            EmbeddedTable::make(),
            Callout::make(self::text('not_searched.title'))->description(self::text('not_searched.text'))->info(),
        ]);
    }

    public function search(): void
    {
        abort_unless(self::canAccess(), 403);
        $name = (string) $this->form->getState()['name'];

        try {
            SearchedName::fromString($name);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['data.name' => self::text('invalid')]);
        }

        $this->searched = $name;
        $this->lookAgain();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records($this->rows(...))
            ->modelLabel(self::text('model.singular'))
            ->pluralModelLabel(self::text('model.plural'))
            ->columns([
                TextColumn::make('text')
                    ->label(self::text('columns.text'))
                    // One column alone, so it fits any width: where it is goes under what it says
                    ->description(static fn (array $record): string => implode('. ', array_filter([$record['place'], $record['warning']])))
                    ->extraAttributes(['style' => 'overflow-wrap: anywhere'])
                    ->wrap(),
            ])
            ->recordUrl(static fn (array $record): ?string => $record['url'], shouldOpenInNewTab: true)
            ->checkIfRecordIsSelectableUsing(static fn (array $record): bool => ! $record['is_by_hand'])
            ->toolbarActions([$this->remove()])
            // Nothing is out of reach: every page, and one place alone
            ->paginated([25, 50, 100])
            ->filters([
                SelectFilter::make(self::PLACE)
                    ->label(self::text('place'))
                    ->options($this->places(...)),
            ])
            ->emptyStateIcon('heroicon-o-magnifying-glass')
            ->emptyStateHeading(fn (): string => self::text($this->searched === null ? 'empty.waiting' : 'empty.none'))
            ->emptyStateDescription(fn (): string => self::text($this->searched === null ? 'empty.waiting_help' : 'empty.none_help'));
    }

    private function remove(): BulkAction
    {
        return BulkAction::make(self::REMOVE)
            ->label(self::text('action'))
            ->icon('heroicon-o-user-minus')
            ->color('danger')
            ->authorize(static fn (): bool => self::canAccess())
            ->modalHeading(self::text('heading'))
            ->modalDescription(self::text('description', ['placeholder' => self::text('placeholder')]))
            ->schema([
                Checkbox::make('confirmation')
                    ->label(self::text('confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('submit'))
            ->action(fn () => $this->removeChosen());
    }

    /**
     * By what was ticked and not by what is still there: anything gone meanwhile is told, not left out
     */
    private function removeChosen(): void
    {
        $chosen = array_values(array_map(strval(...), $this->selectedTableRecords));

        if ($this->searched === null || $chosen === []) {
            return;
        }

        try {
            $done = app(NameRemovalInterface::class)->remove(SearchedName::fromString($this->searched), $chosen, (string) Filament::auth()->id());
        } catch (NameRemovalRefusedException $refused) {
            Notification::make()->danger()->title(self::text('refusals.'.$refused->reason->value))->persistent()->send();
            $this->lookAgain();

            return;
        }

        Notification::make()
            ->success()
            ->title(trans_choice('treasury::personal_data.removal.done', $done->texts, ['count' => $done->texts]))
            ->body($done->years === 0 ? null : trans_choice('treasury::personal_data.removal.done_years', $done->years, ['count' => $done->years]))
            ->send();
        $this->lookAgain();
    }

    private function lookAgain(): void
    {
        $this->matches = null;
        $this->deselectAllTableRecords();
        // The place looked at may have nothing left, which is not that nothing says the name
        $this->removeTableFilters();
        $this->resetPage();
        $this->flushCachedTableRecords();
    }

    /**
     * @param  array<string, array{value?: string|null}>|null  $filters
     * @return LengthAwarePaginator<string, array{text: string, place: string, warning: string|null, url: string|null, is_by_hand: bool}>
     */
    private function rows(int $page, int $recordsPerPage, ?array $filters): LengthAwarePaginator
    {
        $place = $filters[self::PLACE]['value'] ?? null;
        $matches = array_values(array_filter($this->matches(), static fn (NameMatchDTO $match): bool => in_array($place, [null, '', $match->place->value], true)));
        $shown = array_slice($matches, ($page - 1) * $recordsPerPage, $recordsPerPage);

        return new LengthAwarePaginator(
            $this->searched === null ? [] : NameMatches::rows($shown, SearchedName::fromString($this->searched)),
            count($matches),
            $recordsPerPage,
            $page,
        );
    }

    /**
     * Those where there is something, with how much
     *
     * @return array<string, string>
     */
    private function places(): array
    {
        $places = array_count_values(array_map(static fn (NameMatchDTO $match): string => $match->place->value, $this->matches()));
        array_walk($places, static function (int|string &$count, string $place): void {
            $count = NameMatches::placeOf(TextPlace::from($place)).' ('.$count.')';
        });

        return $places;
    }

    /**
     * @return list<NameMatchDTO>
     */
    private function matches(): array
    {
        return $this->matches ??= $this->searched === null ? [] : app(NameSearchInterface::class)->find([SearchedName::fromString($this->searched)]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return (string) __('treasury::personal_data.removal.'.$key, $replace);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.remove-name')]);
    }
}
