<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;

/**
 * In which general assembly something was approved, and where that is written down: what is kept for
 * good of a budget and of the accounts of a year
 */
final class AssemblyFields
{
    public const string DAY = 'assembly_on';

    public const string MINUTES = 'minutes';

    /**
     * @param  list<Component>  $between  what is told of the day written, before both are said in words
     * @param  Closure|null  $from  the first day it could be, as Y-m-d
     * @return list<Component>
     */
    public static function make(array $between = [], ?Closure $from = null): array
    {
        return [
            DatePicker::make(self::DAY)
                ->label(self::text('fields.assembly_on'))
                ->native(false)
                ->displayFormat('d/m/Y')
                ->minDate($from)
                ->maxDate(static fn (): string => app(TimezoneServiceInterface::class)->today()->format('Y-m-d'))
                ->live()
                ->required(),

            TextInput::make(self::MINUTES)
                ->label(self::text('fields.minutes'))
                ->helperText(self::text('helpers.minutes'))
                ->maxLength(Budget::MINUTES_MAX_LENGTH)
                ->live(onBlur: true)
                ->required()
                // `required` lets Unicode spaces through
                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || CatalogueName::normalise($value) === '') {
                        $fail(TreasuryTexts::text('validation.blank'));
                    }
                }),

            ...$between,

            // In words and large, where a slip in the day is seen: it is kept for good. The theme of the
            // panel does not compile the classes of the module
            Callout::make(static fn (Get $get): HtmlString => new HtmlString('<span style="font-size: 1.25rem; line-height: 1.75rem; font-weight: 600">'.e(self::told($get(self::DAY), $get(self::MINUTES)) ?? '').'</span>'))
                ->description(self::text('approve.check'))
                ->warning()
                ->visible(static fn (Get $get): bool => self::told($get(self::DAY), $get(self::MINUTES)) !== null),
        ];
    }

    /**
     * What was written, for the service
     *
     * @param  array<string, mixed>  $data
     * @return array{DateTimeImmutable, string}
     *
     * @throws InvalidArgumentException without a day
     */
    public static function read(array $data): array
    {
        return [
            self::day($data[self::DAY] ?? null) ?? throw new InvalidArgumentException('An assembly has a day'),
            is_string($data[self::MINUTES] ?? null) ? $data[self::MINUTES] : '',
        ];
    }

    public static function day(mixed $written): ?DateTimeImmutable
    {
        try {
            return VoucherFields::day(is_string($written) && $written !== '' ? $written : null);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function inWords(DateTimeInterface $day): string
    {
        return Carbon::instance($day)->isoFormat('LL');
    }

    /**
     * "Asamblea del 14 de marzo de 2027, Acta 1/2027". Null until both are written
     */
    private static function told(mixed $day, mixed $minutes): ?string
    {
        $day = self::day($day);
        $minutes = is_string($minutes) ? CatalogueName::normalise($minutes) : '';

        return ! $day instanceof DateTimeImmutable || $minutes === '' ? null : self::text('approve.assembly', ['day' => self::inWords($day), 'minutes' => $minutes]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('budgets.'.$key, $replace);
    }
}
