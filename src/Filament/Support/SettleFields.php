<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * What an entry settles of something pending, in its form. How much it settles is worked out by the
 * service when it is saved; the form only tells it beforehand.
 */
final class SettleFields
{
    public const string PENDING = 'settles_pending_id';

    public const string WHOLE = 'settles_whole';

    /**
     * Only while there is something to choose, or the entry settled something already. A reversal
     * undoes what it undoes.
     */
    public static function section(): Section
    {
        return Section::make(self::text('title'))
            ->description(self::text('description'))
            ->visible(static fn (Get $get, ?TreasuryEntryModel $record): bool => $record?->reverses_entry_id === null
                && (filled($get(self::PENDING)) || self::offered($get('kind'), $record)->exists()))
            ->schema([
                Select::make(self::PENDING)
                    ->label(self::text('pending'))
                    ->options(static fn (Get $get, ?TreasuryEntryModel $record): array => self::options($get('kind'), $record))
                    ->native(false)
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(self::propose(...)),
                Toggle::make(self::WHOLE)
                    ->label(self::text('whole'))
                    ->helperText(self::text('whole_helper'))
                    ->live()
                    // Paid with as much or more, nothing is left whatever is said here
                    ->visible(static fn (Get $get, ?TreasuryEntryModel $record): bool => self::isForLess($get, $record)),
                TextEntry::make('settles_told')
                    ->hiddenLabel()
                    ->visible(static fn (Get $get, ?TreasuryEntryModel $record): bool => self::left($get(self::PENDING), $record) instanceof Money && MoneyInput::read($get('amount')) instanceof Money)
                    ->state(self::beforehand(...)),
            ]);
    }

    /**
     * @return array{settles_pending_id: string|null, settles_whole: bool}
     */
    public static function fill(Entry $entry): array
    {
        return [self::PENDING => $entry->settles?->pendingId, self::WHOLE => $entry->settlesForLess()];
    }

    /**
     * «Luz de diciembre · salda 90,00 € · cuentan 5,00 € en el ejercicio»
     */
    public static function told(TreasuryEntryModel $entry): string
    {
        return self::text('told', [
            'pending' => $entry->pending->concept ?? '',
            'settled' => TreasuryTexts::money(Money::fromCents(abs($entry->settled_cents))),
            'counted' => TreasuryTexts::signedMoney(Money::fromCents($entry->effect_cents - $entry->settled_cents)),
        ]);
    }

    /**
     * What it was, how much and what for, where the form says nothing yet
     */
    private static function propose(Get $get, Set $set, mixed $state, ?TreasuryEntryModel $record): void
    {
        $pending = is_string($state) && $state !== '' ? TreasuryPendingModel::query()->with(['category', 'activity', 'grant'])->find($state) : null;

        // What follows its source says all but where it is filed
        if (! $pending instanceof TreasuryPendingModel || $record?->payment_id !== null) {
            return;
        }

        $proposed = [
            'amount' => MoneyInput::write($pending->left()),
            'concept' => $pending->concept,
            'category_id' => $pending->category?->is_active === true ? $pending->category_id : null,
            'activity_id' => $pending->activity?->isArchived() === false ? $pending->activity_id : null,
        ];

        foreach ($proposed as $field => $value) {
            if ($value !== null && blank($get($field))) {
                $set($field, $value);
            }
        }

        if ($pending->grant instanceof TreasuryGrantModel) {
            GrantShareFields::proposeSpent($pending->grant, $pending->left(), $get, $set);
        }
    }

    /**
     * What saving it will do: what it settles, what is left and what counts in the year
     */
    private static function beforehand(Get $get, ?TreasuryEntryModel $record): string
    {
        $left = self::left($get(self::PENDING), $record) ?? Money::zero();
        $amount = MoneyInput::read($get('amount')) ?? Money::zero();
        $settled = $get(self::WHOLE) === true || $amount->cents > $left->cents ? $left : $amount;
        $isIncome = $get('kind') === EntryKind::Income->value;
        $counted = $isIncome ? $amount->minus($settled) : $settled->minus($amount);

        return self::text($counted->cents === 0 ? 'beforehand' : 'beforehand_difference', [
            'settled' => TreasuryTexts::money($settled),
            'left' => TreasuryTexts::money($left->minus($settled)),
            'counted' => TreasuryTexts::signedMoney($counted),
        ]);
    }

    private static function isForLess(Get $get, ?TreasuryEntryModel $record): bool
    {
        $left = self::left($get(self::PENDING), $record);
        $amount = MoneyInput::read($get('amount'));

        return $left instanceof Money && $amount instanceof Money && $amount->cents < $left->cents;
    }

    /**
     * What there is to settle, without what the entry itself did
     */
    private static function left(mixed $pendingId, ?TreasuryEntryModel $record): ?Money
    {
        $pending = is_string($pendingId) && $pendingId !== '' ? TreasuryPendingModel::query()->withLeft()->find($pendingId) : null;

        if (! $pending instanceof TreasuryPendingModel) {
            return null;
        }

        return $pending->left()->plus(Money::fromCents($record?->settles_pending_id === $pending->id ? abs($record->settled_cents) : 0));
    }

    /**
     * «Luz de diciembre · 2025 · quedan 90,00 €»
     *
     * @return array<string, string>
     */
    private static function options(mixed $kind, ?TreasuryEntryModel $record): array
    {
        $options = [];

        foreach (self::offered($kind, $record)->withLeft()->with('fiscalYear')->get() as $pending) {
            $options[$pending->id] = self::text('option', [
                'concept' => $pending->concept,
                'year' => self::yearOf($pending),
                'left' => TreasuryTexts::money($pending->left()),
            ]);
        }

        return $options;
    }

    /**
     * Where it comes from: the year that left it, or what the first one opened with
     */
    public static function yearOf(TreasuryPendingModel $pending): string
    {
        return $pending->isOfOpening() ? TreasuryTexts::text('pendings.of_opening') : $pending->fiscalYear->label;
    }

    /**
     * Those an entry of the kind may settle with something left, and the one it settles already
     *
     * @return Builder<TreasuryPendingModel>
     */
    private static function offered(mixed $kind, ?TreasuryEntryModel $record): Builder
    {
        $kind = EntryKind::tryFrom(is_string($kind) ? $kind : '');
        $direction = $kind instanceof EntryKind ? PendingDirection::of($kind) : null;

        return TreasuryPendingModel::query()
            ->where('direction', $direction->value ?? '')
            ->where(static fn (Builder $query): Builder => $query->outstanding()->when(
                $record?->settles_pending_id !== null,
                static fn (Builder $query): Builder => $query->orWhere('treasury_pendings.id', $record?->settles_pending_id),
            ))
            ->orderBy('concept');
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('pendings.settle.'.$key, $replace);
    }
}
