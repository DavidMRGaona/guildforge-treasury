<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Forms\Components\TextInput;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * A field for an amount of euros, written as in Spanish («1.234,56»). Plain text rather than a
 * number field, whose value would travel as a float.
 */
final class MoneyInput
{
    public static function make(string $name, bool $positive = false): TextInput
    {
        return TextInput::make($name)
            ->inputMode('decimal')
            ->suffix('€')
            ->maxLength(20)
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($positive): void {
                $amount = self::read($value);

                if (! $amount instanceof Money) {
                    $fail(TreasuryTexts::text('validation.amount'));
                } elseif ($positive && ! $amount->isPositive()) {
                    $fail(TreasuryTexts::text('validation.amount_positive'));
                }
            });
    }

    /**
     * What a field holds; null when it is not an amount
     */
    public static function read(mixed $state): ?Money
    {
        return is_string($state) || is_int($state) ? Money::tryParse((string) $state) : null;
    }

    /**
     * What a field is filled with: read() takes it back as it was
     */
    public static function write(Money $amount): string
    {
        return $amount->format(',', '');
    }
}
