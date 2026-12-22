<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;
use OverflowException;

/**
 * An amount of euros in whole cents, below zero too (an overdrawn account, a social fund that
 * owes more than it has). Never a float: sums are checked before they are worked out, and what
 * people type is read digit by digit.
 */
final readonly class Money
{
    /** The most one amount written by hand may be, either way: 999.999.999,99 € */
    public const int MAX_CENTS = 99_999_999_999;

    /**
     * Digits, alone or in thousands with points, and one or two decimals after a comma; or after a
     * point. Thousands never start with a zero: "0.500" is no way to write 500
     */
    private const string TYPED_PATTERN = '/^(-?)(?:(\d{1,10}|[1-9]\d{0,2}(?:\.\d{3})+)(?:,(\d{1,2}))?|(\d{1,10})\.(\d{1,2}))$/D';

    private function __construct(public int $cents) {}

    public static function fromCents(int $cents): self
    {
        return new self($cents);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    /**
     * What a person writes, as in Spanish: "1.234,56", "1234,5", "-20"; also "1234.56"
     *
     * @throws InvalidArgumentException when it is not such a number, or it is past the cap
     */
    public static function parse(string $typed): self
    {
        return self::tryParse($typed) ?? throw new InvalidArgumentException('An amount is a number of euros with at most two decimals, up to the cap');
    }

    /**
     * As parse(), null when it cannot be read: what the panel's fields check, so both refuse the same
     */
    public static function tryParse(string $typed): ?self
    {
        if (preg_match(self::TYPED_PATTERN, trim($typed), $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $euros = str_replace('.', '', $parts[2] ?? $parts[4] ?? '');

        // Read before any product: more digits than the cap has never reach an integer
        if (strlen($euros) > 10) {
            return null;
        }

        $cents = (int) $euros * 100 + (int) str_pad($parts[3] ?? $parts[5] ?? '0', 2, '0');
        $money = new self($parts[1] === '-' ? -$cents : $cents);

        return $money->isWithinCap() ? $money : null;
    }

    /**
     * @param  iterable<self>  $amounts
     *
     * @throws OverflowException when the sum is past what an integer holds
     */
    public static function sum(iterable $amounts): self
    {
        $total = self::zero();

        foreach ($amounts as $amount) {
            $total = $total->plus($amount);
        }

        return $total;
    }

    /**
     * Whether it is an amount somebody may write; sums of many may be past it
     */
    public function isWithinCap(): bool
    {
        return $this->cents <= self::MAX_CENTS && $this->cents >= -self::MAX_CENTS;
    }

    public function isPositive(): bool
    {
        return $this->cents > 0;
    }

    public function isNegative(): bool
    {
        return $this->cents < 0;
    }

    /**
     * @throws OverflowException when the sum is past what an integer holds
     */
    public function plus(self $other): self
    {
        if ($other->cents > 0 ? $this->cents > PHP_INT_MAX - $other->cents : $this->cents < PHP_INT_MIN - $other->cents) {
            throw new OverflowException('The sum is past what an integer of cents holds');
        }

        return new self($this->cents + $other->cents);
    }

    /**
     * @throws OverflowException when the difference is past what an integer holds
     */
    public function minus(self $other): self
    {
        if ($other->cents > 0 ? $this->cents < PHP_INT_MIN + $other->cents : $this->cents > PHP_INT_MAX + $other->cents) {
            throw new OverflowException('The difference is past what an integer of cents holds');
        }

        return new self($this->cents - $other->cents);
    }

    /**
     * "1.234,50" with the separators of the language shown
     */
    public function format(string $decimalSeparator, string $thousandsSeparator): string
    {
        return ($this->cents < 0 ? '-' : '')
            .number_format(abs(intdiv($this->cents, 100)), 0, '', $thousandsSeparator)
            .$decimalSeparator
            .sprintf('%02d', abs($this->cents % 100));
    }
}
