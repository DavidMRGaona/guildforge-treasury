<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use DateTimeImmutable;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SettledPending;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Services\OpeningOfGrantsToPay;

/**
 * What an entry settles of something pending, in its form. How much it settles is worked out by the
 * service when it is saved; the form only tells it beforehand.
 */
final class SettleFields
{
    public const string PENDING = 'settles_pending_id';

    public const string WHOLE = 'settles_whole';

    /** What was left when it was chosen, in cents: what is told beforehand is worked out from it */
    private const string LEFT = 'settles_left';

    /** What choosing it wrote in the other fields, to take it back when another one is chosen */
    private const string PROPOSED = 'settles_proposed';

    /**
     * Only while there is something to choose, or the entry settled something already. A reversal
     * undoes what it undoes.
     */
    public static function section(): Section
    {
        return Section::make(self::text('title'))
            ->description(self::text('description'))
            ->visible(static fn (Get $get, ?TreasuryEntryModel $record): bool => $record?->reverses_entry_id === null
                && (filled($get(self::PENDING)) || self::offered($get, $record)->exists()))
            ->schema([
                Hidden::make(self::LEFT),
                Hidden::make(self::PROPOSED),
                Select::make(self::PENDING)
                    ->label(self::text('pending'))
                    ->options(static fn (Get $get, ?TreasuryEntryModel $record): array => self::options($get, $record))
                    ->native(false)
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(self::propose(...)),
                Toggle::make(self::WHOLE)
                    ->label(self::text('whole'))
                    ->helperText(self::text('whole_helper'))
                    ->live()
                    // Paid with as much or more, nothing is left whatever is said here
                    ->visible(self::isForLess(...)),
                TextEntry::make('settles_told')
                    ->label(self::text('told_label'))
                    ->hiddenLabel()
                    ->visible(static fn (Get $get): bool => self::left($get) instanceof Money && self::amount($get) instanceof Money)
                    ->state(self::beforehand(...)),
                Callout::make(self::text('unsaid'))
                    ->warning()
                    ->visible(self::isUnsaid(...)),
            ]);
    }

    /**
     * Money of a grant given back without saying that the opening had it to be paid would stay there as
     * a debt. It is only said: nobody knows whether what is pending is of that grant
     */
    public static function reminder(): Callout
    {
        return Callout::make(self::text('reminder'))
            ->warning()
            ->visible(static fn (Get $get, ?TreasuryEntryModel $record): bool => $record?->reverses_entry_id === null
                && blank($get(self::PENDING))
                && self::ofTheGrants($get, $record)?->isPositive() === true
                && self::offered($get, $record)->where('origin', PendingOrigin::Opening->value)->exists());
    }

    /**
     * Money of a grant given back that settles what is pending without saying whose it is: the grant does
     * not know that it was given back
     */
    private static function isUnsaid(Get $get): bool
    {
        $pendingId = $get(self::PENDING);

        return is_string($pendingId) && $pendingId !== ''
            && GrantShareFields::isUnsharedRepayment($get)
            && TreasuryPendingModel::query()->whereKey($pendingId)->where('origin', PendingOrigin::Opening->value)->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public static function fill(Entry $entry): array
    {
        return [
            self::PENDING => $entry->settles?->pendingId,
            self::WHOLE => self::isWhole($entry),
            self::LEFT => self::leftOf($entry->settles?->pendingId, $entry->settles->amount ?? Money::zero()),
        ];
    }

    /**
     * Whether nothing was to be left of it. Of money given back that is so only while nothing is: less may
     * be of the grant than when it was saved, and what is left there is of something else
     */
    private static function isWhole(Entry $entry): bool
    {
        return $entry->settles instanceof SettledPending
            && $entry->settles->amount->cents > self::worthOf($entry)->cents
            && ($entry->grants->repaid()->cents === 0 || self::leftOf($entry->settles->pendingId, Money::zero()) === '0');
    }

    /**
     * Somebody collected or paid another part of it since it was chosen: the entry settles what there
     * was, and what it does is said rather than left for later
     *
     * @param  array<string, mixed>  $data  what the form held
     */
    public static function warnAbout(Entry $entry, array $data): void
    {
        $left = is_numeric($data[self::LEFT] ?? null) ? Money::fromCents((int) $data[self::LEFT]) : null;

        if (! $entry->settles instanceof SettledPending || ! $left instanceof Money || $entry->isReversal()) {
            return;
        }

        $told = SettledPending::amountOf(self::worthOf($entry), $left, ($data[self::WHOLE] ?? false) === true);

        if ($told->cents !== $entry->settles->amount->cents) {
            Notification::make()
                ->warning()
                ->title(self::text('changed', ['settled' => TreasuryTexts::money($entry->settles->amount), 'told' => TreasuryTexts::money($told)]))
                ->body(self::text('changed_why'))
                ->persistent()
                ->send();
        }
    }

    /**
     * «Luz de diciembre · salda 90,00 € · cuentan 5,00 € en el ejercicio». What more is given back of a
     * grant may have been owed already, so only its accounts say what counts of it
     */
    public static function told(TreasuryEntryModel $entry): string
    {
        $isGivenBack = $entry->grantShares->contains(static fn (TreasuryGrantShareModel $share): bool => $share->kind === GrantShareKind::Repaid->value);

        return self::text($isGivenBack ? 'told_given_back' : 'told', [
            'pending' => $entry->pending->concept ?? '',
            'settled' => TreasuryTexts::money(Money::fromCents(abs($entry->settled_cents))),
            'counted' => TreasuryTexts::signedMoney(Money::fromCents($entry->effect_cents - $entry->settled_cents)),
        ]);
    }

    /**
     * What choosing another one wrote and nobody touched since goes: it was of that one
     */
    public static function retract(Get $get, Set $set): void
    {
        $proposed = $get(self::PROPOSED);

        foreach (is_array($proposed) ? $proposed : [] as $field => $value) {
            if ($field === GrantShareFields::NAME) {
                GrantShareFields::retract($value, $get, $set);
            } elseif ($get($field) === $value) {
                $set($field, null);
            }
        }

        $set(self::PROPOSED, null);
        $set(self::LEFT, null);
    }

    /**
     * What it was, how much and what for, where the form says nothing yet
     */
    private static function propose(Get $get, Set $set, mixed $state, ?TreasuryEntryModel $record): void
    {
        self::retract($get, $set);
        $pending = is_string($state) && $state !== '' ? TreasuryPendingModel::query()->with(['category', 'activity', 'grant'])->find($state) : null;

        if (! $pending instanceof TreasuryPendingModel) {
            return;
        }

        $left = Money::fromCents((int) self::leftOf($pending->id, self::ownOf($pending->id, $record)));
        $set(self::LEFT, (string) $left->cents);

        // What follows its source says all but where it is filed
        if ($record?->payment_id !== null) {
            return;
        }

        $proposed = array_filter([
            'amount' => MoneyInput::write($left),
            'concept' => $pending->concept,
            'category_id' => $pending->category?->is_active === true ? $pending->category_id : null,
            'activity_id' => $pending->activity?->isArchived() === false ? $pending->activity_id : null,
        ], static fn (?string $value, string $field): bool => $value !== null && blank($get($field)), ARRAY_FILTER_USE_BOTH);

        foreach ($proposed as $field => $value) {
            $set($field, $value);
        }

        // What comes in of a grant with something of the opening counts by itself
        $shares = $pending->grant instanceof TreasuryGrantModel && ! $pending->isReceivable() ? GrantShareFields::proposeSpent($pending->grant, $left, $get, $set) : null;
        $set(self::PROPOSED, $shares === null ? $proposed : [...$proposed, GrantShareFields::NAME => $shares]);
    }

    /**
     * What saving it will do, by the rule the service follows: what it settles, what is left and what
     * counts in the year
     */
    private static function beforehand(Get $get, ?TreasuryEntryModel $record): string
    {
        if (self::ofTheGrants($get, $record)?->isPositive() === false) {
            return EntryActions::refusal(EntryRefusal::RepaysNothingLeft);
        }

        [$left, $amount] = [self::left($get) ?? Money::zero(), self::amount($get) ?? Money::zero()];
        $settled = SettledPending::amountOf(self::settling($get, $amount, $record), $left, $get(self::WHOLE) === true);
        $counted = $get('kind') === EntryKind::Income->value ? $amount->minus($settled) : $settled->minus($amount);

        if ($counted->isNegative() && GrantShareFields::givenBack($get)->isPositive()) {
            return self::text('beforehand_given_back', [
                'settled' => TreasuryTexts::money($settled),
                'left' => TreasuryTexts::money($left->minus($settled)),
                'rest' => TreasuryTexts::money($amount->minus($settled)),
            ]);
        }

        return self::text($counted->cents === 0 ? 'beforehand' : 'beforehand_difference', [
            'settled' => TreasuryTexts::money($settled),
            'left' => TreasuryTexts::money($left->minus($settled)),
            'counted' => TreasuryTexts::signedMoney($counted),
        ]);
    }

    private static function isForLess(Get $get, ?TreasuryEntryModel $record): bool
    {
        [$left, $amount] = [self::left($get), self::amount($get)];

        return $left instanceof Money && $amount instanceof Money && self::settling($get, $amount, $record)->cents < $left->cents;
    }

    /**
     * What of the amount may settle it, as the service says when it is saved
     */
    private static function settling(Get $get, Money $amount, ?TreasuryEntryModel $record): Money
    {
        $givenBack = GrantShareFields::givenBack($get);

        return $givenBack->isPositive() ? Money::fromCents(min($givenBack->cents, self::ofTheGrants($get, $record)->cents ?? 0)) : $amount;
    }

    /**
     * The same of an entry that is stored
     */
    private static function worthOf(Entry $entry): Money
    {
        $amount = Entry::amountThatSettles($entry->amount, $entry->grants);

        return $entry->settles instanceof SettledPending && $entry->grants->repaid()->isPositive()
            ? Money::fromCents(min($amount->cents, self::leftOfGrant($entry->grants->shares[0]->grantId, $entry->id)->cents))
            : $amount;
    }

    /**
     * What is left in the opening of the grants the form gives money back of; null when it gives none back
     */
    private static function ofTheGrants(Get $get, ?TreasuryEntryModel $record): ?Money
    {
        $grantIds = GrantShareFields::givenBack($get)->isPositive() ? GrantShareFields::givenBackOf($get) : [];

        return $grantIds === [] ? null : Money::sum(array_map(static fn (string $grantId): Money => self::leftOfGrant($grantId, $record?->id), $grantIds));
    }

    private static function leftOfGrant(string $grantId, ?string $exceptEntryId): Money
    {
        $last = app(FiscalYearRepositoryInterface::class)->last();

        return $last instanceof FiscalYear ? OpeningOfGrantsToPay::leftOf($grantId, $last, $exceptEntryId) : Money::zero();
    }

    private static function amount(Get $get): ?Money
    {
        return MoneyInput::read($get('amount'));
    }

    /**
     * What there was to settle when it was chosen, without what the entry itself does
     */
    private static function left(Get $get): ?Money
    {
        $left = $get(self::LEFT);

        return filled($get(self::PENDING)) && is_numeric($left) ? Money::fromCents((int) $left) : null;
    }

    /**
     * @param  Money  $own  what the entry itself settles of it already
     */
    private static function leftOf(?string $pendingId, Money $own): ?string
    {
        $pending = $pendingId === null ? null : TreasuryPendingModel::query()->withLeft()->find($pendingId);

        return $pending instanceof TreasuryPendingModel ? (string) $pending->left()->plus($own)->cents : null;
    }

    private static function ownOf(string $pendingId, ?TreasuryEntryModel $record): Money
    {
        return Money::fromCents($record?->settles_pending_id === $pendingId ? abs($record->settled_cents) : 0);
    }

    /**
     * «Luz de diciembre · 2025 · quedan 90,00 €»
     *
     * @return array<string, string>
     */
    private static function options(Get $get, ?TreasuryEntryModel $record): array
    {
        $options = [];

        foreach (self::offered($get, $record)->withLeft()->with('fiscalYear')->get() as $pending) {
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
     * Those an entry of the kind and the day may settle with something left, and the one it says
     * already: when its day does not go with it any more, the service says why
     *
     * @return Builder<TreasuryPendingModel>
     */
    private static function offered(Get $get, ?TreasuryEntryModel $record): Builder
    {
        $kind = EntryKind::tryFrom(is_string($get('kind')) ? $get('kind') : '');
        $direction = $kind instanceof EntryKind ? PendingDirection::of($kind) : null;
        $chosen = array_filter([$get(self::PENDING), $record?->settles_pending_id], is_string(...));
        $year = self::yearOn($get('occurred_on'));

        return TreasuryPendingModel::query()
            ->where('direction', $direction->value ?? '')
            ->where(static fn (Builder $query): Builder => $query->whereIn('treasury_pendings.id', $chosen)->orWhere(static fn (Builder $query): Builder => $query
                ->outstanding()
                ->when($year instanceof FiscalYear, static fn (Builder $query): Builder => $query->where(static fn (Builder $query): Builder => $query
                    ->where('origin', PendingOrigin::Opening->value)
                    ->orWhereHas('fiscalYear', static fn (Builder $years): Builder => $years->where('position', '<', $year?->position))))))
            ->orderBy('concept');
    }

    private static function yearOn(mixed $day): ?FiscalYear
    {
        try {
            $day = VoucherFields::day(is_string($day) && $day !== '' ? substr($day, 0, 10) : null);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $day instanceof DateTimeImmutable ? app(FiscalYearRepositoryInterface::class)->containing($day) : null;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('pendings.settle.'.$key, $replace);
    }
}
