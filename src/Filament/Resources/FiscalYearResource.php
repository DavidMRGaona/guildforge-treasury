<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\BaseResource;
use App\Filament\Support\PanelNavigationGroup;
use Closure;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\EquityPosition;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\EditOpening;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ListFiscalYears;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\OpenFirstFiscalYear;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\PrintAnnualAccounts;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewFiscalYear;
use Modules\Treasury\Filament\Support\ClosingTables;
use Modules\Treasury\Filament\Support\FiscalYearActions;
use Modules\Treasury\Filament\Support\OpeningForm;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * «Asociación → Tesorería → Ejercicios»: the fiscal years, and the opening of the first one. Seen with any
 * treasury permission, opened, corrected and deleted with `treasury.manage`
 * (TreasuryFiscalYearPolicy), always through FiscalYearServiceInterface and
 * OpeningServiceInterface. The accounts of each and its closing have a page of their own (ViewClosing).
 */
final class FiscalYearResource extends BaseResource
{
    /** Closed, with figures that have changed since */
    private const string OUTDATED = 'outdated';

    protected static ?string $model = TreasuryFiscalYearModel::class;

    protected static ?string $recordTitleAttribute = 'label';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    /** Among the entries under «Tesorería» */
    protected static ?int $navigationSort = 60;

    protected static ?string $slug = 'ejercicios-de-tesoreria';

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
     * Only the first year is created with a form: the others follow it
     */
    public static function canCreate(): bool
    {
        return parent::canCreate() && ! app(FiscalYearServiceInterface::class)->hasYears();
    }

    /**
     * The panel search leads to the year itself, never to «Corregir la apertura», which is its edit
     * page: whoever looks for a year wants to see it
     */
    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        return self::canView($record) ? self::getUrl('view', ['record' => $record]) : null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(OpeningForm::sections());
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Callout::make(self::text('outdated.explained'))
                ->warning()
                ->visible(static fn (TreasuryFiscalYearModel $record): bool => $record->outdated_since !== null),

            Section::make(self::text('sections.year'))
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    TextEntry::make('label')
                        ->label(self::text('fields.label')),
                    TextEntry::make('period')
                        ->label(self::text('fields.period'))
                        ->state(self::period(...)),
                    TextEntry::make('status')
                        ->label(self::text('fields.status'))
                        ->badge()
                        ->state(self::stateOf(...))
                        ->formatStateUsing(self::status(...))
                        ->color(self::statusColour(...)),
                    TextEntry::make('opened_by')
                        ->label(self::text('fields.opened_by'))
                        ->state(static fn (TreasuryFiscalYearModel $record): string => TreasuryTexts::person($record->opener)),
                ]),

            Section::make(self::text('sections.later'))
                ->description(static fn (TreasuryFiscalYearModel $record): string => self::text(self::whereItComesFrom(self::before($record))))
                ->hidden(static fn (TreasuryFiscalYearModel $record): bool => $record->isFirst())
                ->schema([self::whatWasLeft()]),

            // Once closed, as it was called then: what it opened with is part of its accounts
            Section::make(self::text('sections.later'))
                ->description(self::text('sections.opening_kept'))
                ->visible(static fn (TreasuryFiscalYearModel $record): bool => $record->isFirst() && ! $record->isOpen())
                ->schema([self::keptTable(static fn (TreasuryFiscalYearModel $record): array => ClosingTables::opening(self::accountsOf($record)))]),

            ...self::openingSections(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('label')
                    ->label(self::text('fields.label'))
                    ->searchable()
                    ->wrap(),

                TextColumn::make('status')
                    ->label(self::text('fields.status'))
                    ->badge()
                    ->state(self::stateOf(...))
                    ->formatStateUsing(self::status(...))
                    ->color(self::statusColour(...)),

                TextColumn::make('period')
                    ->label(self::text('fields.period'))
                    ->state(self::period(...))
                    ->visibleFrom('sm'),

                TextColumn::make('opened_by')
                    ->label(self::text('fields.opened_by'))
                    ->state(static fn (TreasuryFiscalYearModel $record): string => TreasuryTexts::person($record->opener))
                    ->wrap()
                    ->visibleFrom('xl'),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with('opener'))
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    ViewAction::make(),
                    FiscalYearActions::closing(),
                    EditAction::make()
                        ->label(TreasuryTexts::text('opening.edit')),
                    FiscalYearActions::delete(),
                ]),
            ])
            ->emptyStateHeading(self::text('empty.heading'))
            ->emptyStateDescription(self::text('empty.description'))
            ->defaultSort('position', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFiscalYears::route('/'),
            'create' => OpenFirstFiscalYear::route('/abrir'),
            'view' => ViewFiscalYear::route('/{record}'),
            'edit' => EditOpening::route('/{record}/apertura'),
            'closing' => ViewClosing::route('/{record}/cierre'),
            'accounts-sheet' => PrintAnnualAccounts::route('/{record}/cierre/hoja'),
        ];
    }

    /**
     * What the first year opened with, one entry per account, loan, deposit, fund and pending
     *
     * @return list<Component>
     */
    private static function openingSections(): array
    {
        $isShown = static fn (TreasuryFiscalYearModel $record): bool => $record->isFirst() && $record->isOpen();
        $columns = ['default' => 1, 'sm' => 2, 'xl' => 4];

        return [
            Section::make(TreasuryTexts::text('opening.sections.balances'))
                ->visible($isShown)
                ->columns($columns)
                ->schema(static fn (): array => array_map(
                    static fn (Account $account): TextEntry => TextEntry::make('balance_'.$account->id)
                        ->label($account->name->value)
                        ->state(TreasuryTexts::money(self::opening()->balanceOf($account->id))),
                    app(OpeningServiceInterface::class)->accounts(),
                )),

            Section::make(TreasuryTexts::text('opening.sections.equity'))
                ->visible(static fn (TreasuryFiscalYearModel $record): bool => $isShown($record) && self::opening()->equity !== [])
                ->columns($columns)
                ->schema(static fn (): array => array_map(
                    static fn (EquityPosition $position): TextEntry => TextEntry::make('equity_'.$position->categoryId)
                        ->label($position->name->value)
                        ->helperText(TreasuryTexts::text('opening.kinds.'.$position->kind->value))
                        ->state(TreasuryTexts::money($position->amount)),
                    self::opening()->equity,
                )),

            Section::make(TreasuryTexts::text('opening.sections.pendings'))
                ->visible(static fn (TreasuryFiscalYearModel $record): bool => $isShown($record) && self::opening()->pendings !== [])
                ->columns($columns)
                ->schema(static fn (): array => array_map(
                    static fn (Pending $pending): TextEntry => TextEntry::make('pending_'.$pending->id)
                        ->label($pending->concept)
                        ->helperText(TreasuryTexts::text('opening.directions.'.$pending->direction->value))
                        ->state(TreasuryTexts::money($pending->amount)),
                    self::opening()->pendings,
                )),

            Section::make(TreasuryTexts::text('opening.sections.fund'))
                ->description(TreasuryTexts::text('opening.sections.fund_description'))
                ->visible($isShown)
                ->columns(['default' => 1, 'sm' => 3])
                ->schema(static function (): array {
                    $opening = self::opening();

                    return [
                        self::total('assets', $opening->assets()),
                        self::total('debts', $opening->debts()),
                        self::total('social_fund', $opening->socialFund()),
                    ];
                }),
        ];
    }

    /**
     * The balance sheet of the year before: what any year but the first one starts with
     */
    private static function whatWasLeft(): View
    {
        return self::keptTable(static function (TreasuryFiscalYearModel $record): array {
            $before = self::before($record);

            return $before instanceof TreasuryFiscalYearModel ? ClosingTables::balance(self::accountsOf($before)->balance) : ['columns' => [], 'rows' => []];
        });
    }

    /**
     * Figures of the accounts of a year; when they cannot be read, it says so in their place
     *
     * @param  Closure(TreasuryFiscalYearModel): array<string, mixed>  $figures
     */
    private static function keptTable(Closure $figures): View
    {
        /** @var view-string $view */
        $view = 'treasury::filament.budget-table';

        return View::make($view)->viewData(static function (TreasuryFiscalYearModel $record) use ($figures): array {
            try {
                return ['table' => $figures($record)];
            } catch (AnnualAccountsUnavailableException) {
                return ['table' => ClosingTables::unreadable()];
            }
        });
    }

    private static function accountsOf(TreasuryFiscalYearModel $year): AnnualAccounts
    {
        return app(ClosingServiceInterface::class)->show($year->id)->accounts;
    }

    /**
     * One left behind by an automatic payment says what it was closed with, and the year after will
     * start from something else
     */
    private static function whereItComesFrom(?TreasuryFiscalYearModel $before): string
    {
        return match (true) {
            $before?->outdated_since !== null => 'sections.later_outdated',
            $before?->status === FiscalYearStatus::Approved->value => 'sections.later_description',
            $before?->status === FiscalYearStatus::Closed->value => 'sections.later_closed',
            default => 'sections.later_open',
        };
    }

    private static function before(TreasuryFiscalYearModel $record): ?TreasuryFiscalYearModel
    {
        return TreasuryFiscalYearModel::query()->where('position', $record->position - 1)->first();
    }

    private static function total(string $name, Money $amount): TextEntry
    {
        return TextEntry::make($name)
            ->label(TreasuryTexts::text('opening.fields.'.$name))
            ->state(TreasuryTexts::money($amount));
    }

    private static function opening(): Opening
    {
        return app(OpeningServiceInterface::class)->current() ?? new Opening([], [], []);
    }

    private static function period(TreasuryFiscalYearModel $record): string
    {
        return TreasuryTexts::period($record->starts_on, $record->ends_on);
    }

    private static function stateOf(TreasuryFiscalYearModel $record): string
    {
        return $record->outdated_since === null ? $record->status : self::OUTDATED;
    }

    private static function status(mixed $state): string
    {
        return is_string($state) ? self::text($state === self::OUTDATED ? 'outdated.status' : 'statuses.'.$state) : '';
    }

    private static function statusColour(mixed $state): string
    {
        return match ($state) {
            FiscalYearStatus::Open->value => 'info',
            FiscalYearStatus::Closed->value => 'warning',
            self::OUTDATED => 'danger',
            default => 'success',
        };
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('years.'.$key);
    }
}
