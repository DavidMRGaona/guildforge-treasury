<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * The number of a bank account, only to show it: without spaces, in capitals and with its control
 * digits right (ISO 13616). Lists show it masked.
 */
final readonly class Iban
{
    public const int MAX_LENGTH = 34;

    /** Country, control digits and the account; the control digits rule out most mistakes */
    private const string PATTERN = '/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/D';

    private const int SPANISH_LENGTH = 24;

    private function __construct(public string $value) {}

    /**
     * @throws InvalidArgumentException when it is not an IBAN
     */
    public static function fromString(string $typed): self
    {
        if (! self::isValid($typed)) {
            throw new InvalidArgumentException('It is not an IBAN');
        }

        return new self(self::normalise($typed));
    }

    public static function isValid(string $typed): bool
    {
        $iban = self::normalise($typed);

        if (preg_match(self::PATTERN, $iban) !== 1) {
            return false;
        }

        if (str_starts_with($iban, 'ES') && strlen($iban) !== self::SPANISH_LENGTH) {
            return false;
        }

        return self::remainder(substr($iban, 4).substr($iban, 0, 4)) === 1;
    }

    /**
     * "ES•• •••• 1332"
     */
    public function masked(): string
    {
        return substr($this->value, 0, 2).'•• •••• '.substr($this->value, -4);
    }

    private static function normalise(string $typed): string
    {
        return strtoupper((string) preg_replace('/\s+/u', '', $typed));
    }

    /**
     * Modulo 97, digit by digit: the whole number is longer than an integer
     */
    private static function remainder(string $rearranged): int
    {
        $remainder = 0;

        foreach (str_split($rearranged) as $character) {
            // A letter counts as two digits, from A = 10 to Z = 35
            $digits = base_convert($character, 36, 10);
            $remainder = ($remainder * 10 ** strlen($digits) + (int) $digits) % 97;
        }

        return $remainder;
    }
}
