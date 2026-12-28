<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\ReversalOptionsDTO;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;

/**
 * How an entry is shared among grants: in its form, and what a reversal undoes of each
 */
final class GrantShareFields
{
    public const string NAME = 'grants';

    /**
     * In the form of an entry: for an expense, and for income of the category of the grants. What is
     * there already stays in sight whatever is chosen after, and so does the place to put it back.
     */
    public static function section(): Section
    {
        return Section::make(self::text('title'))
            ->description(static fn (Get $get): string => self::text($get('kind') === EntryKind::Income->value ? 'description_income' : 'description_expense'))
            ->visible(static fn (Get $get, ?TreasuryEntryModel $record): bool => match ($get('kind')) {
                EntryKind::Expense->value => self::isShared($get, $record) || self::anyToChoose(),
                EntryKind::Income->value => self::isShared($get, $record) || self::isGrantsCategory($get('category_id')),
                default => false,
            })
            ->schema([
                Repeater::make(self::NAME)
                    ->label(self::text('title'))
                    ->hiddenLabel()
                    ->addActionLabel(self::text('add'))
                    ->defaultItems(0)
                    ->maxItems(GrantShareList::MAX)
                    ->reorderable(false)
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        Select::make('grant_id')
                            ->label(self::text('grant'))
                            ->options(static fn (?TreasuryEntryModel $record): array => self::options($record))
                            ->native(false)
                            ->searchable()
                            ->distinct()
                            ->live()
                            ->afterStateUpdated(self::proposeTheRest(...))
                            ->required(),
                        Select::make('kind')
                            ->label(self::text('kind'))
                            ->options(self::kinds(EntryKind::Expense))
                            ->default(GrantShareKind::Spent->value)
                            ->native(false)
                            ->selectablePlaceholder(false)
                            // What is given back is what settles something pending
                            ->live()
                            ->visible(static fn (Get $get): bool => $get('../../kind') === EntryKind::Expense->value)
                            ->required(),
                        MoneyInput::make('amount', positive: true, maxCents: Entry::MAX_CENTS)
                            ->label(self::text('amount'))
                            ->live(onBlur: true)
                            ->required(),
                    ]),
            ]);
    }

    /**
     * What the form says that is given back of the grants
     */
    public static function givenBack(Get $get): Money
    {
        return Money::sum(array_values(array_map(static fn (array $row): Money => MoneyInput::read($row['amount'] ?? null) ?? Money::zero(), self::repaidRows($get))));
    }

    /**
     * The grants the form says that are given back
     *
     * @return list<string>
     */
    public static function givenBackOf(Get $get): array
    {
        return array_values(array_filter(array_column(self::repaidRows($get), 'grant_id'), static fn (mixed $id): bool => is_string($id) && $id !== ''));
    }

    /**
     * Whether it is an expense filed as money of a grant given back, and none is said to be
     */
    public static function isUnsharedRepayment(Get $get): bool
    {
        return $get('kind') === EntryKind::Expense->value && self::isRepaidCategory($get('category_id')) && self::repaidRows($get) === [] && self::anyToChoose();
    }

    /**
     * @return array<array-key, array<array-key, mixed>>
     */
    private static function repaidRows(Get $get): array
    {
        $rows = $get('kind') === EntryKind::Expense->value ? self::rows($get(self::NAME)) : [];

        return array_filter($rows, static fn (array $row): bool => ($row['kind'] ?? null) === GrantShareKind::Repaid->value);
    }

    /**
     * What is said when what the entry becomes takes no grant, and it had some
     */
    public static function dropped(): Callout
    {
        return Callout::make(self::text('dropped'))
            ->warning()
            ->visible(static fn (Get $get): bool => self::rows($get(self::NAME)) !== [] && GrantShareKind::of(EntryKind::tryFrom((string) $get('kind')) ?? EntryKind::Expense) === []);
    }

    /**
     * When the entry becomes of another kind its shares stay, each as that kind may be
     */
    public static function keepFor(mixed $kind, Get $get, Set $set): void
    {
        if ($kind !== EntryKind::Expense->value) {
            return;
        }
        foreach (self::rows($get(self::NAME)) as $key => $row) {
            if (! array_key_exists((string) ($row['kind'] ?? ''), self::kinds(EntryKind::Expense))) {
                $set(self::NAME.'.'.$key.'.kind', GrantShareKind::Spent->value);
            }
        }
    }

    /**
     * When the category changes, what each share is is proposed again, but for those somebody chose
     * otherwise and those their grant does not take
     */
    public static function proposeKinds(Get $get, Set $set, mixed $state, mixed $old): void
    {
        $rows = $get('kind') === EntryKind::Expense->value ? self::rows($get(self::NAME)) : [];
        foreach ($rows as $key => $row) {
            $grant = is_string($row['grant_id'] ?? null) ? TreasuryGrantModel::query()->find($row['grant_id']) : null;
            $kind = $grant instanceof TreasuryGrantModel && ($row['kind'] ?? null) === self::kindFor($grant, $old)->value ? self::kindFor($grant, $state) : null;
            if ($grant instanceof TreasuryGrantModel && $kind instanceof GrantShareKind && GrantStatus::from($grant->status)->takes($kind)) {
                $set(self::NAME.'.'.$key.'.kind', $kind->value);
            }
        }
    }

    /**
     * What was pending and is of a grant is spent on it when it is paid, unless the entry says of which
     * it is already
     *
     * @return array{grant_id: string, amount: string}|null what was proposed, for retract()
     */
    public static function proposeSpent(TreasuryGrantModel $grant, Money $left, Get $get, Set $set): ?array
    {
        if (self::rows($get(self::NAME)) !== [] || ! GrantStatus::from($grant->status)->takes(GrantShareKind::Spent)) {
            return null;
        }

        $amount = Money::fromCents(min($left->cents, MoneyInput::read($get('amount'))->cents ?? $left->cents));
        $set(self::NAME, [Str::uuid()->toString() => [
            'grant_id' => $grant->id,
            'kind' => GrantShareKind::Spent->value,
            'name' => $grant->label(),
            'amount' => MoneyInput::write($amount),
        ]]);

        return ['grant_id' => $grant->id, 'amount' => MoneyInput::write($amount)];
    }

    /**
     * Takes back what was proposed, when it is all there is and nobody changed it
     */
    public static function retract(mixed $proposed, Get $get, Set $set): void
    {
        $rows = array_values(self::rows($get(self::NAME)));

        if (is_array($proposed) && count($rows) === 1 && array_intersect_key($rows[0], $proposed) == $proposed) {
            $set(self::NAME, []);
        }
    }

    private static function kindFor(TreasuryGrantModel $grant, mixed $categoryId): GrantShareKind
    {
        return $grant->status === GrantStatus::Justified->value || self::isRepaidCategory($categoryId) ? GrantShareKind::Repaid : GrantShareKind::Spent;
    }

    /**
     * What a reversal undoes of each grant the entry is shared to
     */
    public static function undone(): Repeater
    {
        return Repeater::make(self::NAME)
            ->label(self::text('undone'))
            ->helperText(self::text('undone_helper'))
            ->addable(false)
            ->deletable(false)
            ->reorderable(false)
            ->visible(static fn (TreasuryEntryModel $record): bool => $record->grantShares->isNotEmpty())
            ->schema([
                Hidden::make('grant_id'),
                Hidden::make('kind'),
                Hidden::make('name'),
                MoneyInput::make('amount', maxCents: Entry::MAX_CENTS, notNegative: true)
                    ->label(static fn (Get $get): string => is_string($get('name')) ? $get('name') : '')
                    ->required(),
            ]);
    }

    /**
     * @return list<array{grant_id: string, kind: string, name: string, amount: string}>
     */
    public static function fill(GrantShareList $shares): array
    {
        $names = $shares->shares === [] ? [] : self::names();

        return array_map(static fn (GrantShare $share): array => [
            'grant_id' => $share->grantId,
            'kind' => $share->kind->value,
            'name' => $names[$share->grantId] ?? '',
            'amount' => MoneyInput::write($share->amount),
        ], $shares->shares);
    }

    /**
     * What undoing a part of an entry undoes of each grant with something left, nothing included
     *
     * @return list<array{grant_id: string, kind: string, name: string, amount: string}>
     */
    public static function proposed(ReversalOptionsDTO $options, Money $undone): array
    {
        $proposal = $options->proposal($undone)->byGrant();

        return array_map(static fn (array $row): array => [
            ...$row,
            'amount' => MoneyInput::write($proposal[$row['grant_id']]->amount ?? Money::zero()),
        ], self::fill($options->grants));
    }

    /**
     * What the form holds, as the services take it; an amount of zero is no share
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    public static function read(array $data, EntryKind $kind): GrantShareList
    {
        $kinds = GrantShareKind::of($kind);
        $shares = [];
        foreach (self::rows($data[self::NAME] ?? null) as $row) {
            $amount = MoneyInput::read($row['amount'] ?? null) ?? throw new InvalidArgumentException('Not an amount');
            $said = GrantShareKind::tryFrom(is_string($row['kind'] ?? null) ? $row['kind'] : '');
            // Only what an expense is may be chosen
            $share = count($kinds) === 1 ? $kinds[0] : $said ?? throw new InvalidArgumentException('Unknown kind of share');
            if ($amount->cents !== 0) {
                $shares[] = new GrantShare(is_string($row['grant_id'] ?? null) ? $row['grant_id'] : '', $share, $amount);
            }
        }

        return new GrantShareList($shares);
    }

    /**
     * "Ayuntamiento · 2026/14: 60,00 € (gasto)", one by one
     *
     * @return list<string>
     */
    public static function told(TreasuryEntryModel $entry): array
    {
        return array_values($entry->grantShares->map(static fn (TreasuryGrantShareModel $share): string => self::text('told', [
            'grant' => $share->grant->label(),
            'amount' => TreasuryTexts::money(Money::fromCents($share->amount_cents)),
            'kind' => mb_strtolower(self::text('kinds.'.$share->kind)),
        ]))->all());
    }

    /**
     * A grant just chosen takes what is still of none, and its activity when the entry has none
     */
    private static function proposeTheRest(Get $get, Set $set, mixed $state): void
    {
        $grant = is_string($state) && $state !== '' ? TreasuryGrantModel::query()->find($state) : null;
        if (! $grant instanceof TreasuryGrantModel) {
            return;
        }

        $isRepaid = $get('../../kind') === EntryKind::Expense->value && self::kindFor($grant, $get('../../category_id')) === GrantShareKind::Repaid;
        $set('kind', ($isRepaid ? GrantShareKind::Repaid : GrantShareKind::Spent)->value);

        $entry = MoneyInput::read($get('../../amount'));
        if ($entry instanceof Money && blank($get('amount'))) {
            $others = Money::sum(array_map(static fn (array $row): Money => MoneyInput::read($row['amount'] ?? null) ?? Money::zero(), self::rows($get('../../'.self::NAME))));
            $rest = $entry->minus($others);
            $set('amount', $rest->isPositive() ? MoneyInput::write($rest) : null);
        }

        // What is given back is no cost of the activity
        if (! $isRepaid && blank($get('../../activity_id'))) {
            $set('../../activity_id', $grant->activity_id);
        }
    }

    /**
     * Those that take something now, and those it already had; only those of what it undoes for a
     * reversal
     *
     * @return array<string, string>
     */
    private static function options(?TreasuryEntryModel $record): array
    {
        $of = static fn (?TreasuryEntryModel $entry): array => $entry instanceof TreasuryEntryModel ? array_values($entry->grantShares->pluck('grant_id')->all()) : [];
        $undoes = $record?->reversed;
        $grants = TreasuryGrantModel::query()
            ->when(
                $undoes instanceof TreasuryEntryModel,
                static fn ($query) => $query->whereKey($of($undoes)),
                static fn ($query) => $query->where(static fn ($query) => $query->whereIn('status', self::statuses())->orWhereIn('id', $of($record))),
            )
            ->orderBy('granter')
            ->orderBy('reference')
            ->get();

        $options = [];
        foreach ($grants as $grant) {
            $options[$grant->id] = $grant->status === GrantStatus::Granted->value
                ? $grant->label()
                : self::text('with_status', ['grant' => $grant->label(), 'status' => mb_strtolower(TreasuryTexts::text('grants.statuses.'.$grant->status))]);
        }

        return $options;
    }

    private static function anyToChoose(): bool
    {
        return TreasuryGrantModel::query()->whereIn('status', self::statuses())->exists();
    }

    /**
     * @return list<string>
     */
    private static function statuses(): array
    {
        // Whatever takes money given back takes money received too
        return array_map(static fn (GrantStatus $status): string => $status->value, GrantStatus::taking(GrantShareKind::Repaid));
    }

    private static function isGrantsCategory(mixed $categoryId): bool
    {
        return is_string($categoryId) && TreasuryCategoryModel::query()->whereKey($categoryId)->where('reserved', ReservedCategory::Grants->value)->exists();
    }

    private static function isRepaidCategory(mixed $categoryId): bool
    {
        return is_string($categoryId) && TreasuryCategoryModel::query()->whereKey($categoryId)->where('model_line', ModelLine::RepaidGrants->value)->exists();
    }

    /**
     * @return array<string, string>
     */
    private static function kinds(EntryKind $kind): array
    {
        return TreasuryTexts::options('grants.shares.kinds', GrantShareKind::of($kind));
    }

    /**
     * @return array<string, string>
     */
    private static function names(): array
    {
        $names = [];
        foreach (TreasuryGrantModel::query()->get(['id', 'granter', 'reference']) as $grant) {
            $names[$grant->id] = $grant->label();
        }

        return $names;
    }

    /**
     * Shared now in the form, or as it is stored
     */
    private static function isShared(Get $get, ?TreasuryEntryModel $record): bool
    {
        return self::rows($get(self::NAME)) !== [] || $record?->grantShares->isNotEmpty() === true;
    }

    /**
     * @return array<array-key, array<array-key, mixed>> by the key the form gives each
     */
    private static function rows(mixed $state): array
    {
        return array_filter(is_array($state) ? $state : [], is_array(...));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('grants.shares.'.$key, $replace);
    }
}
