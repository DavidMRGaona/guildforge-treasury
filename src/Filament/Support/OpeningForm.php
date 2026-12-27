<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use DateTimeImmutable;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use InvalidArgumentException;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\EquityPosition;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\OpeningBalance;
use Modules\Treasury\Domain\ValueObjects\Pending;

/**
 * The form of the opening of the first fiscal year, the same to open it and to correct it: one
 * balance per account, the loans, deposits and money held for others, what was pending, and the
 * social fund worked out as it is written. What the fields refuse, the service refuses again.
 */
final class OpeningForm
{
    /** Rows of each list: far more than any association has, and still one page */
    public const int MAX_ROWS = 100;

    /**
     * @return list<Component>
     */
    public static function sections(): array
    {
        return [
            Section::make(self::text('sections.start'))
                ->visibleOn('create')
                ->schema([
                    Select::make('starts_on')
                        ->label(self::text('fields.starts_on'))
                        ->helperText(self::text('helpers.starts_on'))
                        ->options(self::startOptions(...))
                        ->default(static fn (): string => app(OpeningServiceInterface::class)->yearUnderWay()->format('Y-m-d'))
                        ->selectablePlaceholder(false)
                        ->required(),
                ]),

            Section::make(self::text('sections.balances'))
                ->description(self::text('sections.balances_description'))
                ->columns(['default' => 1, 'md' => 2])
                ->schema(static fn (): array => array_map(self::balance(...), app(OpeningServiceInterface::class)->accounts())),

            Section::make(self::text('sections.equity'))
                ->description(self::text('sections.equity_description'))
                ->schema([self::equity()]),

            Section::make(self::text('sections.pendings'))
                ->description(self::text('sections.pendings_description'))
                ->schema([self::pendings()]),

            Section::make(self::text('sections.fund'))
                ->description(self::text('sections.fund_description'))
                ->columns(['default' => 1, 'sm' => 3])
                ->schema([
                    self::total('assets', static fn (Opening $opening): Money => $opening->assets()),
                    self::total('debts', static fn (Opening $opening): Money => $opening->debts()),
                    self::total('social_fund', static fn (Opening $opening): Money => $opening->socialFund()),
                ]),
        ];
    }

    /**
     * The opening as the form holds it
     *
     * @return array<string, mixed>
     */
    public static function fill(Opening $opening): array
    {
        $balances = [];

        foreach (app(OpeningServiceInterface::class)->accounts() as $account) {
            $balances[$account->id] = MoneyInput::write($opening->balanceOf($account->id));
        }

        return [
            'balances' => $balances,
            'equity' => array_map(static fn (EquityPosition $position): array => [
                'category_id' => $position->categoryId,
                'kind' => $position->kind->value,
                'name' => $position->name->value,
                'amount' => MoneyInput::write($position->amount),
            ], $opening->equity),
            'pendings' => array_map(static fn (Pending $pending): array => [
                'id' => $pending->id,
                'direction' => $pending->direction->value,
                'concept' => $pending->concept,
                'amount' => MoneyInput::write($pending->amount),
            ], $opening->pendings),
        ];
    }

    /**
     * What the form holds, as the service takes it
     *
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    public static function read(array $data): Opening
    {
        $balances = [];

        foreach (self::rows($data['balances'] ?? null) as $accountId => $amount) {
            $balances[] = new OpeningBalance((string) $accountId, self::amount($amount));
        }

        return new Opening(
            $balances,
            array_values(array_map(static fn (mixed $row): EquityPosition => new EquityPosition(
                self::string($row, 'category_id'),
                EquityKind::tryFrom(self::string($row, 'kind') ?? '') ?? throw new InvalidArgumentException('Unknown kind'),
                CatalogueName::fromString(self::string($row, 'name') ?? ''),
                self::amount(self::value($row, 'amount')),
            ), self::rows($data['equity'] ?? null))),
            array_values(array_map(static fn (mixed $row): Pending => new Pending(
                self::string($row, 'id'),
                PendingDirection::tryFrom(self::string($row, 'direction') ?? '') ?? throw new InvalidArgumentException('Unknown direction'),
                self::string($row, 'concept') ?? '',
                self::amount(self::value($row, 'amount')),
            ), self::rows($data['pendings'] ?? null))),
        );
    }

    private static function balance(Account $account): TextInput
    {
        return MoneyInput::make('balances.'.$account->id)
            ->label($account->name->value)
            ->hint(TreasuryTexts::text('accounts.types.'.$account->type->value))
            ->required()
            ->live(onBlur: true)
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($account): void {
                if ($account->type === AccountType::Cash && MoneyInput::read($value)?->isNegative() === true) {
                    $fail(self::text('refusals.cash_overdrawn'));
                }
            });
    }

    private static function equity(): Repeater
    {
        return self::rowsOf('equity')
            ->addActionLabel(self::text('add_equity'))
            ->schema([
                // Which one it was: only an id of this same opening means anything to the service
                Hidden::make('category_id'),
                Select::make('kind')
                    ->label(self::text('fields.kind'))
                    ->options(TreasuryTexts::options('opening.kinds', EquityKind::cases()))
                    ->live()
                    ->required(),
                self::line('name', CatalogueName::MAX_LENGTH)
                    ->helperText(self::text('helpers.name')),
                MoneyInput::make('amount', positive: true)
                    ->label(self::text('fields.left'))
                    ->live(onBlur: true)
                    ->required(),
            ]);
    }

    private static function pendings(): Repeater
    {
        return self::rowsOf('pendings')
            ->addActionLabel(self::text('add_pending'))
            ->schema([
                Hidden::make('id'),
                Select::make('direction')
                    ->label(self::text('fields.direction'))
                    ->options(TreasuryTexts::options('opening.directions', PendingDirection::cases()))
                    ->live()
                    ->required(),
                self::line('concept', Pending::CONCEPT_MAX_LENGTH)
                    ->helperText(self::text('helpers.concept')),
                MoneyInput::make('amount', positive: true)
                    ->label(self::text('fields.amount'))
                    ->live(onBlur: true)
                    ->required(),
            ]);
    }

    private static function rowsOf(string $name): Repeater
    {
        return Repeater::make($name)
            ->label(self::text('sections.'.$name))
            ->hiddenLabel()
            ->defaultItems(0)
            ->maxItems(self::MAX_ROWS)
            ->reorderable(false)
            ->columns(['default' => 1, 'md' => 2, 'xl' => 3]);
    }

    /**
     * A text that cannot be only spaces, Unicode ones included, which `required` lets through
     */
    private static function line(string $name, int $maxLength): TextInput
    {
        return TextInput::make($name)
            ->label(self::text('fields.'.$name))
            ->required()
            ->maxLength($maxLength)
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || CatalogueName::normalise($value) === '') {
                    $fail(TreasuryTexts::text('validation.blank'));
                }
            });
    }

    /**
     * @param  Closure(Opening): Money  $of
     */
    private static function total(string $name, Closure $of): TextEntry
    {
        return TextEntry::make('total_'.$name)
            ->label(self::text('fields.'.$name))
            ->state(static function (Get $get) use ($of): string {
                try {
                    $opening = self::read(['balances' => $get('balances'), 'equity' => self::written($get('equity')), 'pendings' => self::written($get('pendings'))]);
                } catch (InvalidArgumentException) {
                    return self::text('fund_unknown');
                }

                return TreasuryTexts::money($of($opening));
            });
    }

    /**
     * The rows with an amount, with any name: their total shows before they are named
     *
     * @return list<array<string, mixed>>
     */
    private static function written(mixed $rows): array
    {
        $written = [];

        foreach (self::rows($rows) as $row) {
            if (self::string($row, 'amount') !== null) {
                $written[] = [...(is_array($row) ? $row : []), 'name' => '-', 'concept' => '-'];
            }
        }

        return $written;
    }

    /**
     * @return array<string, string>
     */
    private static function startOptions(): array
    {
        $options = [];

        foreach (app(OpeningServiceInterface::class)->startChoices() as $day) {
            $options[$day->format('Y-m-d')] = self::startOption($day);
        }

        return $options;
    }

    private static function startOption(DateTimeImmutable $day): string
    {
        return TreasuryTexts::period($day, $day->modify('+12 months')->modify('-1 day'));
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function amount(mixed $state): Money
    {
        return MoneyInput::read($state) ?? throw new InvalidArgumentException('Not an amount');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function rows(mixed $state): array
    {
        return is_array($state) ? $state : [];
    }

    private static function value(mixed $row, string $key): mixed
    {
        return is_array($row) ? ($row[$key] ?? null) : null;
    }

    private static function string(mixed $row, string $key): ?string
    {
        $value = self::value($row, $key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('opening.'.$key);
    }
}
