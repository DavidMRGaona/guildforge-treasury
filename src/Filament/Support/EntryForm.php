<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\GrantAccountDTO;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

/**
 * The form of an entry. Its fields follow its kind; what they refuse, the service refuses again.
 */
final class EntryForm
{
    /** From where a prize may be subject to withholding of the income tax: only said, never worked out */
    public const int PRIZE_NOTICE_CENTS = GrantAccountDTO::PRIZE_NOTICE_CENTS;

    /**
     * @return list<Component>
     */
    public static function sections(): array
    {
        $fixed = static fn (?TreasuryEntryModel $record): bool => $record?->reverses_entry_id !== null;
        $automatic = static fn (?TreasuryEntryModel $record): bool => $record?->payment_id !== null;
        $is = static fn (EntryKind $kind): Closure => static fn (Get $get): bool => $get('kind') === $kind->value;

        return [
            Callout::make(self::text('reversal.fixed'))
                ->info()
                ->visible($fixed),

            Callout::make(static fn (?TreasuryEntryModel $record): string => self::text('automatic.fixed', ['source' => $record?->payment?->source->label ?? '']))
                ->info()
                ->visible($automatic),

            Callout::make(self::text('matched'))
                ->info()
                ->visible(static fn (?TreasuryEntryModel $record): bool => $record?->statementMatches->isNotEmpty() === true),

            Section::make()
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    ToggleButtons::make('kind')
                        ->label(self::text('fields.kind'))
                        ->options(TreasuryTexts::options('entries.kinds', EntryKind::cases()))
                        ->default(EntryKind::Expense->value)
                        ->inline()
                        ->disabled(static fn (?TreasuryEntryModel $record): bool => $fixed($record) || $automatic($record))
                        ->live()
                        ->afterStateUpdated(static function (Get $get, Set $set, mixed $state): void {
                            $set('category_id', null);
                            $set('movement', null);
                            $set('to_account_id', null);
                            SettleFields::retract($get, $set);
                            $set(SettleFields::PENDING, null);
                            GrantShareFields::keepFor($state, $get, $set);
                        })
                        ->required()
                        ->columnSpanFull(),

                    DatePicker::make('occurred_on')
                        ->label(self::text('fields.occurred_on'))
                        ->helperText(self::text('helpers.occurred_on'))
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->disabled($automatic)
                        ->default(self::today(...))
                        ->maxDate(self::today(...))
                        // What may be settled depends on its year
                        ->live()
                        ->required(),

                    MoneyInput::make('amount', positive: true, maxCents: Entry::MAX_CENTS)
                        ->label(self::text('fields.amount'))
                        ->disabled($automatic)
                        ->live(onBlur: true)
                        ->required(),

                    Select::make('account_id')
                        ->label(static fn (Get $get): string => self::text($get('kind') === EntryKind::Transfer->value ? 'fields.from_account' : 'fields.account'))
                        ->options(static fn (?TreasuryEntryModel $record): array => self::accounts($record?->account_id))
                        ->default(static fn (): ?string => self::onlyAccount())
                        ->native(false)
                        ->disabled($fixed)
                        ->required(),

                    Select::make('to_account_id')
                        ->label(self::text('fields.to_account'))
                        ->options(static fn (?TreasuryEntryModel $record): array => self::accounts($record?->to_account_id))
                        ->native(false)
                        ->different('account_id')
                        ->validationMessages(['different' => self::text('validation.same_account')])
                        ->visible($is(EntryKind::Transfer))
                        ->disabled($fixed)
                        ->required(),

                    Select::make('movement')
                        ->label(self::text('fields.movement'))
                        ->options(TreasuryTexts::options('entries.movements', EquityMovement::cases()))
                        ->native(false)
                        ->live()
                        ->afterStateUpdated(static function (Set $set): void {
                            $set('category_id', null);
                        })
                        ->visible($is(EntryKind::Equity))
                        ->disabled($fixed)
                        ->required(),

                    Select::make('category_id')
                        ->label(self::text('fields.category'))
                        ->helperText(static fn (Get $get): ?string => $get('kind') === EntryKind::Equity->value ? self::text('helpers.equity_category') : null)
                        ->options(static fn (Get $get, ?TreasuryEntryModel $record): array => self::categories($get('kind'), $get('movement'), $record?->category_id, $automatic($record)))
                        ->native(false)
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(GrantShareFields::proposeKinds(...))
                        ->hidden($is(EntryKind::Transfer))
                        ->disabled($fixed)
                        ->required(),

                    Select::make('activity_id')
                        ->label(self::text('fields.activity'))
                        ->helperText(self::text('helpers.activity'))
                        ->options(static fn (?TreasuryEntryModel $record): array => self::activities($record?->activity_id))
                        ->native(false)
                        ->searchable()
                        ->visible(static fn (Get $get): bool => EntryKind::tryFrom((string) $get('kind'))?->takesActivity() === true)
                        ->disabled($fixed),

                    Callout::make(self::text('prize_notice'))
                        ->warning()
                        ->visible(static fn (Get $get): bool => self::isBigPrize($get('category_id'), $get('amount')))
                        ->columnSpanFull(),

                    TextInput::make('concept')
                        ->label(self::text('fields.concept'))
                        ->disabled($automatic)
                        ->maxLength(Entry::CONCEPT_MAX_LENGTH)
                        ->required()
                        // `required` lets Unicode spaces through
                        ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || CatalogueName::normalise($value) === '') {
                                $fail(TreasuryTexts::text('validation.blank'));
                            }
                        })
                        ->columnSpanFull(),

                    TextInput::make('counterparty')
                        ->label(self::text('fields.counterparty'))
                        // Who paid is of its source to say, to who may see it
                        ->hidden($automatic)
                        ->helperText(self::text('helpers.counterparty'))
                        ->maxLength(Entry::COUNTERPARTY_MAX_LENGTH)
                        ->columnSpanFull(),

                    Textarea::make('notes')
                        ->label(self::text('fields.notes'))
                        ->rows(3)
                        ->maxLength(Entry::NOTES_MAX_LENGTH)
                        // A reversal always says why
                        ->required($fixed)
                        ->columnSpanFull(),
                ]),

            SettleFields::section(),
            GrantShareFields::section(),
            SettleFields::reminder(),
            SettleFields::reminderOfTheGrant(),
            GrantShareFields::dropped(),

            Section::make(TreasuryTexts::text('vouchers.title'))
                ->description(TreasuryTexts::text('vouchers.description'))
                ->visibleOn('create')
                ->schema([VoucherFields::repeater()]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fill(Entry $entry): array
    {
        return [
            'kind' => $entry->kind->value,
            'occurred_on' => $entry->occurredOn->format('Y-m-d'),
            'amount' => MoneyInput::write($entry->amount),
            'account_id' => $entry->accountId,
            'to_account_id' => $entry->toAccountId,
            'movement' => $entry->movement?->value,
            'category_id' => $entry->categoryId,
            'activity_id' => $entry->activityId,
            'concept' => $entry->concept,
            'counterparty' => $entry->counterparty,
            'notes' => $entry->notes,
            GrantShareFields::NAME => GrantShareFields::fill($entry->grants),
            ...SettleFields::fill($entry),
        ];
    }

    /**
     * What the form holds, as the service takes it
     *
     * @param  array<string, mixed>  $data
     * @param  TreasuryEntryModel|null  $edited  says what the fields of a reversal or of an automatic one, fixed, do not send
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    public static function read(array $data, ?TreasuryEntryModel $edited = null): EntryDataDTO
    {
        $value = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        $kind = EntryKind::tryFrom($value('kind') ?? $edited->kind ?? '') ?? throw new InvalidArgumentException('Unknown kind');
        $automatic = $edited?->payment_id !== null ? $edited : null;

        return new EntryDataDTO(
            kind: $kind,
            occurredOn: VoucherFields::day($value('occurred_on') ?? $automatic?->occurred_on->format('Y-m-d')) ?? throw new InvalidArgumentException('An entry has a day'),
            accountId: $value('account_id') ?? $edited->account_id ?? throw new InvalidArgumentException('An entry has an account'),
            amount: ($automatic instanceof TreasuryEntryModel ? Money::fromCents($automatic->amount_cents) : MoneyInput::read($data['amount'] ?? null)) ?? throw new InvalidArgumentException('Not an amount'),
            concept: $value('concept') ?? $automatic->concept ?? '',
            toAccountId: $value('to_account_id'),
            categoryId: $value('category_id'),
            movement: EquityMovement::tryFrom($value('movement') ?? ''),
            counterparty: $value('counterparty'),
            notes: $value('notes'),
            activityId: $value('activity_id'),
            grants: GrantShareKind::of($kind) === [] ? new GrantShareList : GrantShareFields::read($data, $kind),
            settlesPendingId: $value(SettleFields::PENDING),
            settlesWhole: ($data[SettleFields::WHOLE] ?? false) === true,
        );
    }

    public static function isBigPrize(mixed $categoryId, mixed $amount): bool
    {
        $money = MoneyInput::read($amount);

        return is_string($categoryId) && $money instanceof Money && $money->cents > self::PRIZE_NOTICE_CENTS
            && TreasuryCategoryModel::query()->whereKey($categoryId)->where('is_prize', true)->exists();
    }

    /**
     * Those that take entries, and the one it already had
     *
     * @return array<string, string>
     */
    private static function accounts(?string $current): array
    {
        /** @var array<string, string> $accounts */
        $accounts = TreasuryAccountModel::query()
            ->where(static fn ($query) => $query->where('is_active', true)->when($current !== null, static fn ($query) => $query->orWhere('id', $current)))
            ->orderBy('sort')
            ->pluck('name', 'id')
            ->all();

        return $accounts;
    }

    private static function onlyAccount(): ?string
    {
        $accounts = array_keys(self::accounts(null));

        return count($accounts) === 1 ? $accounts[0] : null;
    }

    /**
     * Those of its kind (and of the loan, deposit or fund its movement is of), and the one it had.
     * One that follows its source is never of the grants: what is shared among them is written by hand
     *
     * @return array<string, string>
     */
    public static function categories(mixed $kind, mixed $movement, ?string $current, bool $isAutomatic): array
    {
        $type = EntryKind::tryFrom(is_string($kind) ? $kind : '')?->categoryType();
        $equity = EquityMovement::tryFrom(is_string($movement) ? $movement : '')?->kind();

        /** @var array<string, string> $categories */
        $categories = TreasuryCategoryModel::query()
            ->where('type', $type->value ?? '')
            ->when($isAutomatic, static fn ($query) => $query->where(static fn ($query) => $query->whereNull('reserved')->orWhere('reserved', '!=', ReservedCategory::Grants->value)))
            ->when($equity !== null, static fn ($query) => $query->where('equity_kind', $equity?->value))
            ->where(static fn ($query) => $query->where('is_active', true)->when($current !== null, static fn ($query) => $query->orWhere('id', $current)))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        return $categories;
    }

    /**
     * Those that take entries, and the one it already had
     *
     * @return array<string, string>
     */
    public static function activities(?string $current): array
    {
        /** @var array<string, string> $activities */
        $activities = TreasuryActivityModel::query()
            ->where(static fn ($query) => $query->where('is_archived', false)->when($current !== null, static fn ($query) => $query->orWhere('id', $current)))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        return $activities;
    }

    private static function today(): string
    {
        return app(TimezoneServiceInterface::class)->today()->format('Y-m-d');
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('entries.'.$key, $replace);
    }
}
