<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\MoneyLeftOver;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * The form of a grant. What its fields refuse, the service refuses again.
 */
final class GrantForm
{
    /**
     * @return list<Component>
     */
    public static function sections(): array
    {
        $wasGranted = static fn (Get $get): bool => self::status($get('status'))?->wasGranted() === true;

        return [
            Section::make()
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    self::named('granter', Grant::GRANTER_MAX_LENGTH),
                    self::named('reference', Grant::REFERENCE_MAX_LENGTH),
                    Select::make('activity_id')
                        ->label(self::text('fields.activity'))
                        ->helperText(self::text('helpers.activity'))
                        ->options(static fn (?TreasuryGrantModel $record): array => EntryForm::activities($record?->activity_id))
                        ->native(false)
                        ->searchable()
                        ->required(),
                    Select::make('status')
                        ->label(self::text('fields.status'))
                        ->helperText(static fn (Get $get): ?string => self::status($get('status')) instanceof GrantStatus ? self::text('helpers.statuses.'.self::status($get('status'))->value) : null)
                        ->options(TreasuryTexts::options('grants.statuses', GrantStatus::cases()))
                        ->default(GrantStatus::Requested->value)
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->live()
                        ->required(),
                    Textarea::make('purpose')
                        ->label(self::text('fields.purpose'))
                        ->helperText(self::text('helpers.purpose'))
                        ->rows(2)
                        ->maxLength(Grant::PURPOSE_MAX_LENGTH)
                        ->columnSpanFull(),
                ]),

            Section::make(self::text('sections.money'))
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    MoneyInput::make('requested', positive: true, maxCents: Money::MAX_CENTS)
                        ->label(self::text('fields.requested')),
                    MoneyInput::make('granted', positive: true, maxCents: Money::MAX_CENTS)
                        ->label(self::text('fields.granted'))
                        ->required($wasGranted),
                    self::day('granted_on')
                        ->live()
                        ->required($wasGranted),
                ]),

            self::before(),

            Section::make(self::text('sections.days'))
                ->description(self::text('helpers.days'))
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    self::day('runs_from'),
                    self::day('runs_until')
                        ->rule(static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            $from = $get('runs_from');
                            // Both as Y-m-d, with a time after it at most
                            if (is_string($from) && is_string($value) && $from !== '' && substr($value, 0, 10) < substr($from, 0, 10)) {
                                $fail(TreasuryTexts::text('activities.validation.ends_before'));
                            }
                        }),
                    self::day('justify_by')
                        ->helperText(self::text('helpers.justify_by')),
                ]),

            Section::make(self::text('sections.justification'))
                ->schema([
                    Textarea::make('report')
                        ->label(self::text('fields.report'))
                        ->helperText(self::text('helpers.report'))
                        ->rows(8)
                        ->autosize()
                        ->maxLength(Grant::REPORT_MAX_LENGTH),
                    Textarea::make('notes')
                        ->label(self::text('fields.notes'))
                        ->helperText(self::text('helpers.notes'))
                        ->rows(3)
                        ->maxLength(Grant::NOTES_MAX_LENGTH),
                ]),
        ];
    }

    /**
     * @return array<string, string|list<string>|null>
     */
    public static function fill(Grant $grant): array
    {
        return [
            'granter' => $grant->granter,
            'reference' => $grant->reference,
            'activity_id' => $grant->activityId,
            'status' => $grant->status->value,
            'purpose' => $grant->purpose,
            'requested' => $grant->requested instanceof Money ? MoneyInput::write($grant->requested) : null,
            'granted' => $grant->granted instanceof Money ? MoneyInput::write($grant->granted) : null,
            'granted_on' => $grant->grantedOn?->format('Y-m-d'),
            'runs_from' => $grant->runsFrom?->format('Y-m-d'),
            'runs_until' => $grant->runsUntil?->format('Y-m-d'),
            'justify_by' => $grant->justifyBy?->format('Y-m-d'),
            'report' => $grant->report,
            'notes' => $grant->notes,
            'received_before' => $grant->before->received instanceof Money ? MoneyInput::write($grant->before->received) : null,
            'spent_before' => $grant->before->spent instanceof Money ? MoneyInput::write($grant->before->spent) : null,
            'opening_pendings' => array_keys(array_intersect_key(self::openingPendings($grant->id, PendingDirection::Receivable), array_flip($grant->before->pendingIds))),
            'opening_to_pay' => array_keys(array_intersect_key(self::openingPendings($grant->id, PendingDirection::Payable), array_flip($grant->before->pendingIds))),
        ];
    }

    /**
     * What the form holds, as the service takes it
     *
     * @param  array<string, mixed>  $data
     * @param  MoneyLeftOver|null  $acceptedLeft  what whoever closes it took in the dialog
     *
     * @throws InvalidArgumentException when something in it is not valid
     */
    public static function read(array $data, ?MoneyLeftOver $acceptedLeft = null): GrantDataDTO
    {
        $value = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;
        $money = static fn (string $key): ?Money => $value($key) === null ? null : MoneyInput::read($value($key)) ?? throw new InvalidArgumentException('Not an amount');

        return new GrantDataDTO(
            granter: $value('granter') ?? '',
            reference: $value('reference') ?? '',
            activityId: $value('activity_id') ?? '',
            status: self::status($data['status'] ?? null) ?? throw new InvalidArgumentException('Unknown status'),
            purpose: $value('purpose'),
            requested: $money('requested'),
            granted: $money('granted'),
            grantedOn: VoucherFields::day($value('granted_on')),
            runsFrom: VoucherFields::day($value('runs_from')),
            runsUntil: VoucherFields::day($value('runs_until')),
            justifyBy: VoucherFields::day($value('justify_by')),
            report: $value('report'),
            notes: $value('notes'),
            before: new GrantBefore(
                $money('received_before'),
                $money('spent_before'),
                array_values(array_filter([...self::chosen($data['opening_pendings'] ?? null), ...self::chosen($data['opening_to_pay'] ?? null)], is_string(...))),
            ),
            acceptedLeft: $acceptedLeft,
        );
    }

    /**
     * @return array<mixed>
     */
    private static function chosen(mixed $ids): array
    {
        return is_array($ids) ? $ids : [];
    }

    /**
     * What there was of one granted before the first fiscal year. What says something of it already
     * shows it whatever it says now: hidden, saving would take it away without a word.
     */
    private static function before(): Section
    {
        return Section::make(self::text('sections.before'))
            ->columns(['default' => 1, 'md' => 2])
            ->visible(static function (Get $get, ?TreasuryGrantModel $record): bool {
                $first = app(FiscalYearRepositoryInterface::class)->first();
                $grantedOn = $get('granted_on');

                return ($record instanceof TreasuryGrantModel && ($record->received_before_cents !== null || $record->spent_before_cents !== null || $record->openingPendings->isNotEmpty()))
                    || ($first instanceof FiscalYear && self::status($get('status'))?->wasGranted() === true
                        // Both as Y-m-d, with a time after it at most
                        && is_string($grantedOn) && $grantedOn !== '' && substr($grantedOn, 0, 10) < $first->startsOn->format('Y-m-d'));
            })
            ->schema([
                MoneyInput::make('received_before', positive: true, maxCents: Money::MAX_CENTS)
                    ->label(self::text('fields.received_before'))
                    ->helperText(static fn (): string => GrantBeforeTexts::text('received_helper')),
                MoneyInput::make('spent_before', positive: true, maxCents: Money::MAX_CENTS)
                    ->label(self::text('fields.spent_before'))
                    ->helperText(self::text('before.spent_helper')),
                Select::make('opening_pendings')
                    ->label(self::text('fields.opening_pendings'))
                    ->helperText(self::text('before.pendings_helper'))
                    ->options(static fn (?TreasuryGrantModel $record): array => self::openingPendings($record?->id, PendingDirection::Receivable))
                    ->multiple()
                    ->native(false)
                    ->visible(static fn (?TreasuryGrantModel $record): bool => self::openingPendings($record?->id, PendingDirection::Receivable) !== [])
                    ->columnSpanFull(),
                Select::make('opening_to_pay')
                    ->label(self::text('fields.opening_to_pay'))
                    ->helperText(self::text('before.to_pay_helper'))
                    ->options(static fn (?TreasuryGrantModel $record): array => self::openingPendings($record?->id, PendingDirection::Payable))
                    ->multiple()
                    ->native(false)
                    ->visible(static fn (?TreasuryGrantModel $record): bool => self::openingPendings($record?->id, PendingDirection::Payable) !== [])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * What the opening had that way and is of no other grant, settled since or not
     *
     * @return array<string, string>
     */
    private static function openingPendings(?string $grantId, PendingDirection $direction): array
    {
        return TreasuryPendingModel::query()
            ->where('origin', PendingOrigin::Opening->value)
            ->where('direction', $direction->value)
            ->where(static fn (Builder $query): Builder => $query->whereNull('grant_id')->when($grantId !== null, static fn (Builder $query): Builder => $query->orWhere('grant_id', $grantId)))
            ->orderBy('sort')
            ->get()
            ->mapWithKeys(static fn (TreasuryPendingModel $pending): array => [$pending->id => GrantBeforeTexts::pending($pending)])
            ->all();
    }

    private static function named(string $name, int $maxLength): TextInput
    {
        return TextInput::make($name)
            ->label(self::text('fields.'.$name))
            ->helperText(self::text('helpers.'.$name))
            ->required()
            ->maxLength($maxLength)
            // `required` lets Unicode spaces through
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || CatalogueName::normalise($value) === '') {
                    $fail(TreasuryTexts::text('validation.blank'));
                }
            });
    }

    private static function day(string $name): DatePicker
    {
        return DatePicker::make($name)
            ->label(self::text('fields.'.$name))
            ->native(false)
            ->displayFormat('d/m/Y');
    }

    private static function status(mixed $value): ?GrantStatus
    {
        return $value instanceof GrantStatus ? $value : GrantStatus::tryFrom(is_string($value) ? $value : '');
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('grants.'.$key);
    }
}
