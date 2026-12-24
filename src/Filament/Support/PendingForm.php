<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\PendingDataDTO;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * The form of something a year leaves pending. What its fields refuse, the service refuses again.
 */
final class PendingForm
{
    /**
     * @return list<Component>
     */
    public static function sections(): array
    {
        return [
            Section::make()
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    ToggleButtons::make('direction')
                        ->label(self::text('fields.direction'))
                        ->options(TreasuryTexts::options('opening.directions', PendingDirection::cases()))
                        ->default(PendingDirection::Payable->value)
                        ->inline()
                        ->live()
                        ->afterStateUpdated(static function (Set $set): void {
                            $set('category_id', null);
                            $set('grant_id', null);
                        })
                        ->required()
                        ->columnSpanFull(),

                    Select::make('fiscal_year_id')
                        ->label(self::text('fields.year'))
                        ->helperText(self::text('helpers.year'))
                        ->options(static fn (): array => self::years())
                        ->default(static fn (): ?string => array_key_first(self::years()))
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->visibleOn('create')
                        ->required(),

                    MoneyInput::make('amount', positive: true, maxCents: Money::MAX_CENTS)
                        ->label(self::text('fields.amount'))
                        ->required(),

                    TextInput::make('concept')
                        ->label(self::text('fields.concept'))
                        ->helperText(self::text('helpers.concept'))
                        ->maxLength(Pending::CONCEPT_MAX_LENGTH)
                        ->required()
                        // `required` lets Unicode spaces through
                        ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || CatalogueName::normalise($value) === '') {
                                $fail(TreasuryTexts::text('validation.blank'));
                            }
                        })
                        ->columnSpanFull(),

                    Select::make('category_id')
                        ->label(self::text('fields.category'))
                        ->helperText(self::text('helpers.category'))
                        ->options(static fn (Get $get, ?TreasuryPendingModel $record): array => self::categories(self::direction($get('direction'))?->categoryType(), $record?->category_id))
                        ->native(false)
                        ->searchable()
                        ->required(),

                    Select::make('activity_id')
                        ->label(self::text('fields.activity'))
                        ->helperText(self::text('helpers.activity'))
                        ->options(static fn (?TreasuryPendingModel $record): array => EntryForm::activities($record?->activity_id))
                        ->native(false)
                        ->searchable(),

                    Select::make('grant_id')
                        ->label(self::text('fields.grant'))
                        ->helperText(self::text('helpers.grant'))
                        ->options(static fn (?TreasuryPendingModel $record): array => self::grants($record?->grant_id))
                        ->native(false)
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(static function (Get $get, Set $set, mixed $state): void {
                            $grant = is_string($state) && $state !== '' ? TreasuryGrantModel::query()->find($state) : null;

                            if ($grant instanceof TreasuryGrantModel && blank($get('activity_id'))) {
                                $set('activity_id', $grant->activity_id);
                            }
                        })
                        ->visible(static fn (Get $get, ?TreasuryPendingModel $record): bool => $get('direction') === PendingDirection::Payable->value && self::grants($record?->grant_id) !== []),
                ]),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    public static function fill(PendingItem $pending): array
    {
        return [
            'direction' => $pending->direction->value,
            'amount' => MoneyInput::write($pending->amount),
            'concept' => $pending->concept,
            'category_id' => $pending->categoryId,
            'activity_id' => $pending->activityId,
            'grant_id' => $pending->grantId,
        ];
    }

    /**
     * What the form holds, as the service takes it
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    public static function read(array $data): PendingDataDTO
    {
        $value = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;

        return new PendingDataDTO(
            direction: self::direction($data['direction'] ?? null) ?? throw new InvalidArgumentException('Unknown direction'),
            concept: $value('concept') ?? '',
            amount: MoneyInput::read($data['amount'] ?? null) ?? throw new InvalidArgumentException('Not an amount'),
            categoryId: $value('category_id') ?? '',
            activityId: $value('activity_id'),
            grantId: $value('grant_id'),
        );
    }

    /**
     * Those of a type that take new things, but for those of what comes of a grant or goes back, which
     * is worked out, and the one it already had
     *
     * @return array<string, string>
     */
    public static function categories(?CategoryType $type, ?string $current = null): array
    {
        /** @var array<string, string> $categories */
        $categories = TreasuryCategoryModel::query()
            ->where('type', $type->value ?? '')
            ->where(static fn ($query) => $query->whereNull('reserved')->orWhere('reserved', '!=', ReservedCategory::Grants->value))
            ->where('model_line', '!=', ModelLine::RepaidGrants->value)
            ->where(static fn ($query) => $query->where('is_active', true)->when($current !== null, static fn ($query) => $query->orWhere('id', $current)))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        return $categories;
    }

    /**
     * The years it may be left by, the oldest first: the one about to be closed
     *
     * @return array<string, string>
     */
    private static function years(): array
    {
        return array_column(array_map(static fn (FiscalYear $year): array => [$year->id, $year->label], app(FiscalYearRepositoryInterface::class)->open()), 1, 0);
    }

    /**
     * Those that take expenses, and the one it already had
     *
     * @return array<string, string>
     */
    private static function grants(?string $current): array
    {
        $grants = [];
        $rows = TreasuryGrantModel::query()
            ->whereIn('status', array_map(static fn (GrantStatus $status): string => $status->value, GrantStatus::taking(GrantShareKind::Spent)))
            ->when($current !== null, static fn ($query) => $query->orWhere('id', $current))
            ->orderBy('granter')
            ->orderBy('reference')
            ->get();

        foreach ($rows as $grant) {
            $grants[$grant->id] = $grant->label();
        }

        return $grants;
    }

    private static function direction(mixed $value): ?PendingDirection
    {
        return $value instanceof PendingDirection ? $value : PendingDirection::tryFrom(is_string($value) ? $value : '');
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('pendings.'.$key);
    }
}
