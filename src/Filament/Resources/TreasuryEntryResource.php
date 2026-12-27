<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources;

use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\BaseResource;
use App\Filament\Support\PanelNavigationGroup;
use Closure;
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
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\CreateTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ManagePayments;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\EntryForm;
use Modules\Treasury\Filament\Support\GrantActions;
use Modules\Treasury\Filament\Support\GrantShareFields;
use Modules\Treasury\Filament\Support\PaymentActions;
use Modules\Treasury\Filament\Support\RecordTexts;
use Modules\Treasury\Filament\Support\SettleFields;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;

/**
 * «Asociación → Tesorería»: the ledger, the module's main entry. Seen with any treasury permission,
 * written with `treasury.manage` (TreasuryEntryPolicy), always through EntryServiceInterface and
 * VoucherServiceInterface.
 */
final class TreasuryEntryResource extends BaseResource
{
    protected static ?string $model = TreasuryEntryModel::class;

    protected static ?string $recordTitleAttribute = 'concept';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    /** The module's slot in «Asociación» (core, docs/modules/README.md → Navigation groups) */
    protected static ?int $navigationSort = 50;

    protected static ?string $slug = 'tesoreria';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Association->getLabel();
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
     * There is somewhere to enter it: a year that is open
     */
    public static function canCreate(): bool
    {
        return parent::canCreate() && app(FiscalYearRepositoryInterface::class)->oldestOpen() !== null;
    }

    /**
     * The panel search leads to the entry itself, whether it may still be changed or not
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
        return $record instanceof TreasuryEntryModel
            ? [self::text('fields.occurred_on') => $record->occurred_on->format('d/m/Y'), self::text('fields.amount') => self::amount($record)]
            : [];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(EntryForm::sections());
    }

    public static function infolist(Schema $schema): Schema
    {
        /** @var view-string $vouchers */
        $vouchers = 'treasury::filament.vouchers';

        return $schema->columns(1)->components([
            Callout::make(TreasuryTexts::text('payments.review.notice'))
                ->description(TreasuryTexts::text('payments.review.explained'))
                ->warning()
                ->visible(PaymentActions::isToReview(...)),
            Callout::make(static fn (TreasuryEntryModel $record): string => (string) RecordTexts::forgotten($record))
                ->description(TreasuryTexts::text('entries.forgotten.explained'))
                ->info()
                ->visible(static fn (TreasuryEntryModel $record): bool => $record->forgotten_at !== null),
            Section::make()
                ->columns(['default' => 1, 'sm' => 2, 'xl' => 4])
                ->schema([
                    TextEntry::make('occurred_on')
                        ->label(self::text('fields.occurred_on'))
                        ->date('d/m/Y'),
                    TextEntry::make('kind')
                        ->label(self::text('fields.kind'))
                        ->badge()
                        ->color('gray')
                        ->state(static fn (TreasuryEntryModel $record): string => self::text($record->movement === null ? 'kinds.'.$record->kind : 'movements.'.$record->movement)),
                    TextEntry::make('amount')
                        ->label(self::text('fields.amount'))
                        ->state(self::amount(...))
                        ->color(self::amountColour(...)),
                    TextEntry::make('year')
                        ->label(TreasuryTexts::text('years.fields.label'))
                        ->state(static fn (TreasuryEntryModel $record): string => $record->fiscalYear->label.' · '.TreasuryTexts::text('years.statuses.'.$record->fiscalYear->status)),
                    TextEntry::make('account')
                        ->label(self::text('fields.account'))
                        ->state(self::account(...)),
                    TextEntry::make('category')
                        ->label(self::text('fields.category'))
                        ->state(static fn (TreasuryEntryModel $record): ?string => $record->category?->name)
                        ->placeholder('—'),
                    TextEntry::make('activity')
                        ->label(self::text('fields.activity'))
                        ->visible(static fn (TreasuryEntryModel $record): bool => $record->activity !== null)
                        ->state(static fn (TreasuryEntryModel $record): ?string => $record->activity?->name)
                        ->url(static fn (TreasuryEntryModel $record): ?string => $record->activity_id === null ? null : TreasuryActivityResource::getUrl('view', ['record' => $record->activity_id])),
                    TextEntry::make('grants')
                        ->label(TreasuryTexts::text('grants.shares.title'))
                        ->visible(static fn (TreasuryEntryModel $record): bool => $record->grantShares->isNotEmpty())
                        ->state(GrantShareFields::told(...))
                        ->listWithLineBreaks()
                        ->columnSpanFull(),
                    TextEntry::make('settles')
                        ->label(TreasuryTexts::text('pendings.settle.title'))
                        ->visible(static fn (TreasuryEntryModel $record): bool => $record->pending !== null)
                        ->state(SettleFields::told(...))
                        ->url(static fn (TreasuryEntryModel $record): ?string => $record->settles_pending_id === null ? null : TreasuryPendingResource::getUrl('view', ['record' => $record->settles_pending_id]))
                        ->columnSpanFull(),
                    TextEntry::make('counterparty')
                        ->label(self::text('fields.counterparty'))
                        ->hidden(self::isAutomatic(...))
                        ->placeholder('—'),
                    TextEntry::make('payer')
                        ->label(self::text('fields.payer'))
                        ->visible(self::isAutomatic(...))
                        ->state(static fn (ViewTreasuryEntry $livewire): ?string => $livewire->payer()?->title)
                        ->url(static fn (ViewTreasuryEntry $livewire): ?string => $livewire->payer()?->url)
                        ->placeholder('—'),
                    TextEntry::make('source')
                        ->label(self::text('fields.source'))
                        ->visible(self::isAutomatic(...))
                        ->state(static fn (TreasuryEntryModel $record): ?string => $record->payment?->source?->label),
                    TextEntry::make('source_paid_on')
                        ->label(self::text('fields.source_paid_on'))
                        ->visible(static fn (TreasuryEntryModel $record): bool => $record->payment?->paid_on !== null && ! $record->payment->paid_on->isSameDay($record->occurred_on))
                        ->state(static fn (TreasuryEntryModel $record): ?string => $record->payment?->paid_on?->format('d/m/Y')),
                    TextEntry::make('created_by')
                        ->label(self::text('fields.created_by'))
                        ->state(static fn (TreasuryEntryModel $record): string => $record->payment_id !== null && $record->created_by === null
                            ? self::text('automatic.by')
                            : TreasuryTexts::person($record->creator)),
                    TextEntry::make('statement')
                        ->label(self::text('fields.statement'))
                        ->visible(static fn (TreasuryEntryModel $record): bool => $record->bankLines()->isNotEmpty())
                        // Its day and nothing else: the text of the bank is only for whoever looks after the ledger
                        ->state(static fn (TreasuryEntryModel $record): array => array_values($record->bankLines()->map(static fn (TreasuryStatementLineModel $line): string => self::text('statement_line', [
                            'account' => $line->account->name, 'day' => $line->occurred_on->format('d/m/Y'),
                        ]))->all()))
                        ->listWithLineBreaks(),
                    TextEntry::make('concept')
                        ->label(self::text('fields.concept'))
                        ->columnSpanFull(),
                    TextEntry::make('notes')
                        ->label(self::text('fields.notes'))
                        ->visible(static fn (TreasuryEntryModel $record): bool => $record->notes !== null)
                        ->columnSpanFull(),
                    TextEntry::make('reverses')
                        ->label(self::text('reversal.of'))
                        ->visible(static fn (TreasuryEntryModel $record): bool => $record->reversed !== null)
                        ->state(static fn (TreasuryEntryModel $record): string => $record->reversed === null ? '' : self::summary($record->reversed))
                        ->url(static fn (TreasuryEntryModel $record): ?string => $record->reversed === null ? null : self::getUrl('view', ['record' => $record->reversed]))
                        ->columnSpanFull(),
                    TextEntry::make('reversals')
                        ->label(self::text('reversal.plural'))
                        ->visible(static fn (TreasuryEntryModel $record): bool => $record->reversals->isNotEmpty())
                        ->state(static fn (TreasuryEntryModel $record): array => array_values($record->reversals->map(self::summary(...))->all()))
                        ->listWithLineBreaks()
                        ->columnSpanFull(),
                ]),

            Section::make(TreasuryTexts::text('vouchers.title'))
                ->schema([
                    Callout::make(TreasuryTexts::text('vouchers.grant_without_file'))
                        ->warning()
                        ->visible(self::isGrantWithoutFile(...)),
                    View::make($vouchers)
                        ->viewData(static fn (TreasuryEntryModel $record): array => ['vouchers' => $record->vouchers]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('occurred_on')
                    ->label(self::text('fields.occurred_on'))
                    ->date('d/m/Y')
                    ->sortable()
                    ->visibleFrom('sm'),

                TextColumn::make('concept')
                    ->label(self::text('fields.concept'))
                    // Where the day and the activity have no room for a column of their own
                    ->description(static fn (TreasuryEntryModel $record, ListTreasuryEntries $livewire): HtmlString => new HtmlString(
                        '<span class="sm:hidden">'.$record->occurred_on->format('d/m/Y').'</span>'
                        .'<span class="block">'.e($livewire->payerOf($record)?->title).'</span>'
                        .implode('', array_map(static fn (string $mark): string => '<span class="block" style="font-weight: 600">'.e($mark).'</span>', $livewire->marksOf($record)))
                        .($record->activity === null ? '' : '<span class="block 2xl:hidden">'.e($record->activity->name).'</span>'),
                    ))
                    ->searchable()
                    ->wrap(),

                TextColumn::make('category')
                    ->label(self::text('fields.category'))
                    ->state(static fn (TreasuryEntryModel $record): ?string => $record->category?->name)
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('md'),

                TextColumn::make('account')
                    ->label(self::text('fields.account'))
                    ->state(self::account(...))
                    ->wrap()
                    ->visibleFrom('xl'),

                TextColumn::make('activity')
                    ->label(self::text('fields.activity'))
                    ->state(static fn (TreasuryEntryModel $record): ?string => $record->activity?->name)
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('2xl'),

                TextColumn::make('amount')
                    ->label(self::text('fields.amount'))
                    ->state(self::amount(...))
                    ->color(self::amountColour(...))
                    ->alignment(Alignment::End),
            ])
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['fiscalYear', 'account', 'toAccount', 'category', 'activity', 'payment']))
            ->description(static fn (ListTreasuryEntries $livewire): string => $livewire->totals())
            ->filters([
                SelectFilter::make('fiscal_year_id')
                    // On every filter: the dialog of a row stays open when a change takes it out of them meanwhile
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('filters.year'))
                    ->options(static fn (): array => TreasuryFiscalYearModel::query()->orderByDesc('position')->pluck('label', 'id')->all())
                    ->default(self::yearNow(...)),

                SelectFilter::make('account')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('filters.account'))
                    ->options(static fn (): array => TreasuryAccountModel::query()->orderBy('sort')->pluck('name', 'id')->all())
                    ->query(static fn (Builder $query, array $data): Builder => is_string($data['value'] ?? null) && $data['value'] !== ''
                        ? $query->where(static fn (Builder $query): Builder => $query->where('account_id', $data['value'])->orWhere('to_account_id', $data['value']))
                        : $query),

                SelectFilter::make('category_id')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('filters.category'))
                    ->options(static fn (): array => TreasuryCategoryModel::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),

                SelectFilter::make('activity_id')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('filters.activity'))
                    ->options(self::activities(...))
                    ->searchable(),

                SelectFilter::make('grant')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('filters.grant'))
                    ->options(static fn (): array => TreasuryGrantModel::query()->orderBy('granter')->orderBy('reference')->get()->mapWithKeys(static fn (TreasuryGrantModel $grant): array => [$grant->id => $grant->label()])->all())
                    ->searchable()
                    ->query(static fn (Builder $query, array $data): Builder => is_string($data['value'] ?? null) && $data['value'] !== ''
                        ? self::ofGrant($query, $data['value'])
                        : $query),
                SelectFilter::make('origin')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('filters.origin'))
                    ->options([
                        'by_hand' => self::text('filters.origins.by_hand'),
                        'automatic' => self::text('filters.origins.automatic'),
                        'statement' => self::text('filters.origins.statement'),
                    ])
                    ->query(static fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'by_hand' => $query->whereNull('payment_id')->whereDoesntHave('statementMatches', static fn (Builder $matches): Builder => $matches->where('is_entered', true)),
                        'automatic' => $query->whereNotNull('payment_id'),
                        'statement' => $query->whereHas('statementMatches', static fn (Builder $matches): Builder => $matches->where('is_entered', true)),
                        default => $query,
                    }),
                SelectFilter::make('notice')
                    ->excludeWhenResolvingRecord()
                    ->label(self::text('filters.notice'))
                    ->options([
                        'unclassified' => self::text('filters.notices.unclassified'),
                        'source_unavailable' => self::text('filters.notices.source_unavailable'),
                        'big_prize' => self::text('filters.notices.big_prize'),
                        'grant_unshared' => self::text('filters.notices.grant_unshared'),
                        'no_bank_line' => self::text('filters.notices.no_bank_line'),
                    ])
                    ->query(static fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'unclassified' => self::unclassified($query),
                        'source_unavailable' => self::sourceUnavailable($query),
                        'big_prize' => $query->where('amount_cents', '>', EntryForm::PRIZE_NOTICE_CENTS)
                            ->whereIn('category_id', TreasuryCategoryModel::query()->select('id')->where('is_prize', true)),
                        // Of an open year or not: in an approved one it only says what was left
                        'grant_unshared' => self::grantUnshared($query),
                        'no_bank_line' => self::withoutBankLine($query),
                        default => $query,
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    ViewAction::make(),
                    EditAction::make(),
                    EntryActions::vouchers(),
                    EntryActions::reverse(),
                    PaymentActions::keep(),
                    PaymentActions::annul(),
                    ChangeHistory::entry(),
                    EntryActions::delete(),
                ]),
            ])
            ->emptyStateHeading(static fn (): string => self::text(self::yearNow() === null ? 'empty.no_year' : 'empty.heading'))
            ->emptyStateDescription(static fn (): string => self::text(self::yearNow() === null ? 'empty.no_year_description' : 'empty.description'))
            ->defaultSort(static fn (Builder $query): Builder => $query->orderByDesc('occurred_on')->orderByDesc('id'));
    }

    /**
     * As the page of the grant tells: an expense of it, while something is expected of it, with some
     * voucher that is only a link
     */
    private static function isGrantWithoutFile(TreasuryEntryModel $record): bool
    {
        return $record->vouchers->contains(static fn (TreasuryVoucherModel $voucher): bool => $voucher->file_path === null)
            && $record->grantShares->contains(static function (TreasuryGrantShareModel $share) use ($record): bool {
                $status = GrantStatus::from($share->grant->status);

                return $status->wasGranted() && ! $status->isOver() && $record->spentLeftOf($share->grant_id) > 0;
            });
    }

    /**
     * The ledger with what is of an activity, whatever the year
     */
    public static function urlOfActivity(string $activityId): string
    {
        return self::getUrl('index', ['filters' => ['fiscal_year_id' => ['value' => ''], 'activity_id' => ['value' => $activityId]]]);
    }

    /**
     * The ledger with what moved an account, whatever the year
     */
    public static function urlOfAccount(string $accountId): string
    {
        return self::getUrl('index', ['filters' => ['fiscal_year_id' => ['value' => ''], 'account' => ['value' => $accountId]]]);
    }

    /**
     * The ledger with what is of a grant, whatever the year
     */
    public static function urlOfGrant(string $grantId): string
    {
        return self::getUrl('index', ['filters' => ['fiscal_year_id' => ['value' => ''], 'grant' => ['value' => $grantId]]]);
    }

    /**
     * @param  Builder<TreasuryEntryModel>  $query
     * @return Builder<TreasuryEntryModel>
     */
    private static function ofGrant(Builder $query, string $grantId): Builder
    {
        return $query->ofGrant($grantId);
    }

    /**
     * Those whose source has the payment no more, whatever the year
     */
    public static function urlOfUnavailable(): string
    {
        return self::getUrl('index', ['filters' => ['fiscal_year_id' => ['value' => ''], 'notice' => ['value' => 'source_unavailable']]]);
    }

    /**
     * What came in in the category of the grants with some part of none. What settles something
     * pending whole counted already, and cannot be shared; of what the opening had to be collected of
     * a grant it is known which one, also of what was over.
     *
     * @param  Builder<TreasuryEntryModel>  $query
     * @return Builder<TreasuryEntryModel>
     */
    public static function grantUnshared(Builder $query): Builder
    {
        return GrantActions::notWhollyShared($query->where('kind', EntryKind::Income->value)
            ->whereNull('reverses_entry_id')
            ->whereRaw('settled_cents < amount_cents')
            ->whereDoesntHave('pending', static fn (Builder $pendings): Builder => $pendings->whereNotNull('grant_id'))
            ->whereIn('category_id', TreasuryCategoryModel::query()->select('id')->where('reserved', ReservedCategory::Grants->value)));
    }

    /**
     * The entries in force of the payments their source lost
     *
     * @param  Builder<TreasuryEntryModel>  $query
     * @return Builder<TreasuryEntryModel>
     */
    public static function sourceUnavailable(Builder $query): Builder
    {
        return $query
            ->whereNull('reverses_entry_id')
            ->whereDoesntHave('reversals')
            ->whereHas('payment', static fn (Builder $payment): Builder => $payment->whereNotNull('unavailable_since'));
    }

    /**
     * Those of an account and a day the bank has given a statement of, that go with none of its lines:
     * a charge that never came, or one written twice. A correction is no movement of the bank.
     *
     * @param  Builder<TreasuryEntryModel>  $query
     * @return Builder<TreasuryEntryModel>
     */
    public static function withoutBankLine(Builder $query): Builder
    {
        $isMissing = static fn (string $column): Closure => static fn (Builder $side): Builder => $side
            ->whereExists(TreasuryStatementImportModel::query()
                ->whereColumn('treasury_statement_imports.account_id', 'treasury_entries.'.$column)
                ->whereColumn('treasury_statement_imports.from_on', '<=', 'treasury_entries.occurred_on')
                ->whereColumn('treasury_statement_imports.to_on', '>=', 'treasury_entries.occurred_on'))
            // One that adds up to its line no more is as good as none
            ->whereNotExists(TreasuryStatementLineModel::query()
                ->settled()
                ->whereHas('matches', static fn (Builder $matches): Builder => $matches
                    ->whereColumn('treasury_statement_matches.entry_id', 'treasury_entries.id')
                    ->whereColumn('treasury_statement_matches.account_id', 'treasury_entries.'.$column)));

        return $query
            ->whereNull('reverses_entry_id')
            ->whereDoesntHave('reversals')
            ->where(static fn (Builder $sides): Builder => $sides->where($isMissing('account_id'))->orWhere($isMissing('to_account_id')));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTreasuryEntries::route('/'),
            'create' => CreateTreasuryEntry::route('/create'),
            'payments' => ManagePayments::route('/cobros'),
            'view' => ViewTreasuryEntry::route('/{record}'),
            'edit' => EditTreasuryEntry::route('/{record}/edit'),
        ];
    }

    private static function isAutomatic(TreasuryEntryModel $record): bool
    {
        return $record->payment_id !== null;
    }

    /**
     * What it does to its account; a transfer, which only moves money, has no sign
     */
    private static function amount(TreasuryEntryModel $record): string
    {
        return $record->kind === EntryKind::Transfer->value
            ? TreasuryTexts::money(Money::fromCents($record->amount_cents))
            : TreasuryTexts::signedMoney(Money::fromCents($record->effect_cents));
    }

    private static function amountColour(TreasuryEntryModel $record): string
    {
        return match (true) {
            $record->kind === EntryKind::Transfer->value => 'gray',
            $record->effect_cents > 0 => 'success',
            default => 'danger',
        };
    }

    /**
     * «Banco», or «Banco → Caja» for a transfer; the other way round when it is reversed
     */
    private static function account(TreasuryEntryModel $record): string
    {
        $to = $record->toAccount;

        if (! $to instanceof TreasuryAccountModel) {
            return $record->account->name;
        }

        return $record->effect_cents < 0 ? $record->account->name.' → '.$to->name : $to->name.' → '.$record->account->name;
    }

    public static function summary(TreasuryEntryModel $record): string
    {
        return $record->occurred_on->format('d/m/Y').' · '.$record->concept.' · '.self::amount($record);
    }

    /**
     * Every activity by name, those archived after the others and saying so
     *
     * @return array<string, string>
     */
    private static function activities(): array
    {
        $activities = [];

        foreach (TreasuryActivityModel::query()->orderBy('is_archived')->orderBy('name')->get(['id', 'name', 'is_archived']) as $activity) {
            $activities[$activity->id] = $activity->isArchived() ? self::text('filters.archived_activity', ['name' => $activity->name]) : $activity->name;
        }

        return $activities;
    }

    /**
     * The year under way, or the last one there is
     */
    private static function yearNow(): ?string
    {
        $years = app(FiscalYearRepositoryInterface::class);

        return ($years->containing(app(TimezoneServiceInterface::class)->today()) ?? $years->last())?->id;
    }

    /**
     * Those of the account the settings keep for payments not yet looked at; none without one
     *
     * @param  Builder<TreasuryEntryModel>  $query
     * @return Builder<TreasuryEntryModel>
     */
    public static function unclassified(Builder $query): Builder
    {
        $account = app(TreasurySettingsInterface::class)->current()->unclassifiedAccountId;

        return $account === null ? $query->whereRaw('1 = 0') : $query->where('account_id', $account);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('entries.'.$key, $replace);
    }
}
