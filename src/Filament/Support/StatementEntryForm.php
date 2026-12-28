<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;

/**
 * What is said of the entry written from a line of the bank, or from several: its day, its amount
 * and its account are the bank's, so they are not asked. What the fields refuse, the service refuses
 * again.
 */
final class StatementEntryForm
{
    /**
     * @param  bool  $isOne  whether it is for one line, which may be shared among grants and settle
     *                       something pending
     */
    public static function fields(bool $isOne): Component
    {
        $is = static fn (EntryKind $kind): \Closure => static fn (Get $get): bool => $get('kind') === $kind->value;

        return Group::make([
            // As the fields of the ledger look for them; the service takes the bank's
            Hidden::make('amount')->dehydrated(false),
            Hidden::make('occurred_on')->dehydrated(false),
            Hidden::make('is_money_in')->dehydrated(false),
            Hidden::make('account_id')->dehydrated(false),
            Hidden::make('bank_text')->dehydrated(false),

            ToggleButtons::make('kind')
                ->label(self::entry('fields.kind'))
                ->options(static fn (Get $get): array => TreasuryTexts::options('entries.kinds', self::kinds((bool) $get('is_money_in'))))
                ->inline()
                ->live()
                ->afterStateUpdated(static function (Get $get, Set $set, mixed $state): void {
                    $set('category_id', null);
                    $set('movement', null);
                    $set('other_account_id', null);
                    SettleFields::retract($get, $set);
                    $set(SettleFields::PENDING, null);
                    GrantShareFields::keepFor($state, $get, $set);
                })
                ->required(),

            Select::make('other_account_id')
                ->label(static fn (Get $get): string => self::entry((bool) $get('is_money_in') ? 'fields.from_account' : 'fields.to_account'))
                ->options(static fn (Get $get): array => self::otherAccounts($get('account_id')))
                ->native(false)
                ->visible($is(EntryKind::Transfer))
                ->required(),

            Select::make('movement')
                ->label(self::entry('fields.movement'))
                ->options(static fn (Get $get): array => TreasuryTexts::options('entries.movements', array_filter(
                    EquityMovement::cases(),
                    static fn (EquityMovement $movement): bool => $movement->isMoneyIn() === (bool) $get('is_money_in'),
                )))
                ->native(false)
                ->live()
                ->afterStateUpdated(static function (Set $set): void {
                    $set('category_id', null);
                })
                ->visible($is(EntryKind::Equity))
                ->required(),

            Select::make('category_id')
                ->label(self::entry('fields.category'))
                ->options(static fn (Get $get): array => EntryForm::categories($get('kind'), $get('movement'), null, false))
                ->native(false)
                ->searchable()
                ->live()
                ->afterStateUpdated(GrantShareFields::proposeKinds(...))
                ->hidden($is(EntryKind::Transfer))
                ->required(),

            Select::make('activity_id')
                ->label(self::entry('fields.activity'))
                ->helperText(self::entry('helpers.activity'))
                ->options(static fn (): array => EntryForm::activities(null))
                ->native(false)
                ->searchable()
                ->visible(static fn (Get $get): bool => EntryKind::tryFrom((string) $get('kind'))?->takesActivity() === true),

            Callout::make(self::entry('prize_notice'))
                ->warning()
                ->visible(static fn (Get $get): bool => EntryForm::isBigPrize($get('category_id'), $get('amount'))),

            ...self::concept($isOne),

            TextInput::make('counterparty')
                ->label(self::entry('fields.counterparty'))
                ->helperText(self::entry('helpers.counterparty'))
                ->maxLength(Entry::COUNTERPARTY_MAX_LENGTH),

            Textarea::make('notes')
                ->label(self::entry('fields.notes'))
                ->rows(2)
                ->maxLength(Entry::NOTES_MAX_LENGTH),

            ...($isOne ? [SettleFields::section(), GrantShareFields::section(), SettleFields::reminder(), SettleFields::reminderOfTheGrant(), GrantShareFields::dropped()] : []),
        ])
            // The fields of the ledger ask for the entry being edited, and there is none
            ->model(TreasuryEntryModel::class);
    }

    /**
     * @param  StatementEntryDTO|null  $said  of the last line like it
     * @return array<string, mixed>
     */
    public static function fill(TreasuryStatementLineModel $line, bool $isOne, ?StatementEntryDTO $said = null): array
    {
        $isMoneyIn = $line->amount_cents > 0;

        return [
            'amount' => $isOne ? MoneyInput::write(Money::fromCents(abs($line->amount_cents))) : null,
            'occurred_on' => $line->occurred_on->format('Y-m-d'),
            'is_money_in' => $isMoneyIn,
            'account_id' => $line->account_id,
            'bank_text' => $isOne ? $line->text : null,
            'kind' => ($said->kind ?? ($isMoneyIn ? EntryKind::Income : EntryKind::Expense))->value,
            'other_account_id' => $said?->otherAccountId,
            'movement' => $said?->movement?->value,
            'category_id' => $said?->categoryId,
            'activity_id' => $said?->activityId,
            'concept' => $said?->concept,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    public static function read(array $data): StatementEntryDTO
    {
        $value = static fn (string $key): ?string => is_string($data[$key] ?? null) && trim($data[$key]) !== '' ? $data[$key] : null;
        $kind = EntryKind::tryFrom($value('kind') ?? '') ?? throw new InvalidArgumentException('Unknown kind');

        return new StatementEntryDTO(
            kind: $kind,
            // Null is what the bank wrote: only when somebody says so, never for leaving it blank
            concept: ($data['use_bank_text'] ?? null) === true ? null : $value('concept') ?? '',
            categoryId: $value('category_id'),
            movement: EquityMovement::tryFrom($value('movement') ?? ''),
            otherAccountId: $value('other_account_id'),
            activityId: $value('activity_id'),
            counterparty: $value('counterparty'),
            notes: $value('notes'),
            grants: GrantShareKind::of($kind) === [] ? new GrantShareList : GrantShareFields::read($data, $kind),
            settlesPendingId: $kind->takesActivity() ? $value(SettleFields::PENDING) : null,
            settlesWhole: ($data[SettleFields::WHOLE] ?? null) === true,
        );
    }

    /**
     * Never filled with what the bank wrote: it names people, and the concept is in the reports.
     * Taking it is something somebody decides.
     *
     * @return list<Component>
     */
    private static function concept(bool $isOne): array
    {
        $isTaken = static fn (Get $get): bool => ! $isOne && $get('use_bank_text') === true;
        $concept = TextInput::make('concept')
            ->label(self::entry('fields.concept'))
            ->maxLength(Entry::CONCEPT_MAX_LENGTH)
            ->hidden($isTaken)
            ->required();

        return $isOne
            ? [$concept->hintAction(Action::make('useBankText')
                ->label(StatementTexts::text('enter.use_text'))
                ->visible(static fn (Get $get): bool => filled($get('bank_text')))
                ->action(static function (Get $get, Set $set): void {
                    $set('concept', mb_substr((string) $get('bank_text'), 0, Entry::CONCEPT_MAX_LENGTH));
                }))]
            : [
                $concept,
                Checkbox::make('use_bank_text')
                    ->label(StatementTexts::text('enter_many.use_text'))
                    ->helperText(StatementTexts::text('enter_many.use_text_help'))
                    ->live(),
            ];
    }

    /**
     * @return list<EntryKind>
     */
    private static function kinds(bool $isMoneyIn): array
    {
        return [$isMoneyIn ? EntryKind::Income : EntryKind::Expense, EntryKind::Transfer, EntryKind::Equity];
    }

    /**
     * @return array<string, string>
     */
    private static function otherAccounts(mixed $accountId): array
    {
        /** @var array<string, string> $accounts */
        $accounts = TreasuryAccountModel::query()
            ->where('is_active', true)
            ->when(is_string($accountId) && $accountId !== '', static fn ($query) => $query->whereKeyNot($accountId))
            ->orderBy('sort')
            ->pluck('name', 'id')
            ->all();

        return $accounts;
    }

    private static function entry(string $key): string
    {
        return TreasuryTexts::text('entries.'.$key);
    }
}
