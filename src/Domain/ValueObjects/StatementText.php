<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use Normalizer;

/**
 * What a bank writes of a movement, as it is kept: in one line, and with the numbers of accounts and
 * cards masked, since telling one movement from another needs none of them.
 */
final class StatementText
{
    public const int MAX_LENGTH = 500;

    /** Where an IBAN may begin, with as much after it as the longest one takes, in groups or not */
    private const string IBAN_PATTERN = '/(?<![\p{L}\p{N}])[A-Z]{2}\d{2}(?: ?[A-Z0-9]){11,30}/iu';

    private const int IBAN_MIN_LENGTH = 15;

    private const string ACCOUNT_PATTERN = '/(?<!\d)\d{4}[ -]?\d{4}[ -]?\d{2}[ -]?\d{6}(\d{4})(?!\d)/';

    private const string CARD_PATTERN = '/(?<!\d)\d{4}([ -]?)\d{4}\1\d{4}\1(\d{4})(?!\d)/';

    public static function clean(#[\SensitiveParameter] string $written): string
    {
        // Breaks and tabs are spaces; other controls and what turns the direction of a text, nothing
        $text = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $written);
        $text = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $text));

        return rtrim(mb_substr(self::masked($text), 0, self::MAX_LENGTH));
    }

    /**
     * What two texts are compared by: banks change capitals, accents and spaces from one file to another
     */
    public static function comparable(#[\SensitiveParameter] string $clean): string
    {
        $decomposed = Normalizer::normalize(mb_strtoupper($clean), Normalizer::FORM_D);

        return trim((string) preg_replace(['/\p{Mn}+/u', '/\s+/u'], ['', ' '], $decomposed === false ? $clean : $decomposed));
    }

    /**
     * The accounts a text names
     *
     * @return list<Iban>
     */
    public static function ibansIn(#[\SensitiveParameter] string $text): array
    {
        preg_match_all(self::IBAN_PATTERN, $text, $found);

        return array_values(array_filter(array_map(static fn (string $match): ?Iban => self::ibanAtStart($match)[0], $found[0])));
    }

    private static function masked(#[\SensitiveParameter] string $text): string
    {
        $text = (string) preg_replace_callback(self::IBAN_PATTERN, static fn (array $match): string => self::withoutIban($match[0]), $text);
        $text = (string) preg_replace(self::ACCOUNT_PATTERN, '•••• $1', $text);

        return (string) preg_replace_callback(
            self::CARD_PATTERN,
            static fn (array $match): string => self::isCard($match[0]) ? '•••• '.$match[2] : $match[0],
            $text,
        );
    }

    private static function withoutIban(#[\SensitiveParameter] string $found): string
    {
        [$iban, $rest] = self::ibanAtStart($found);

        return $iban instanceof Iban ? $iban->masked().$rest : $found;
    }

    /**
     * The words after an IBAN in groups look like more of it: the longest beginning that is one, and
     * what follows as it was
     *
     * @return array{Iban|null, string}
     */
    private static function ibanAtStart(#[\SensitiveParameter] string $found): array
    {
        for ($length = strlen($found); $length >= self::IBAN_MIN_LENGTH; $length--) {
            $candidate = substr($found, 0, $length);

            if (! ctype_alnum($found[$length] ?? ' ') && ! str_ends_with($candidate, ' ') && Iban::isValid($candidate)) {
                return [Iban::fromString($candidate), substr($found, $length)];
            }
        }

        return [null, $found];
    }

    /**
     * Whether its last digit is the control one (Luhn)
     */
    private static function isCard(#[\SensitiveParameter] string $number): bool
    {
        $sum = 0;

        foreach (array_reverse(str_split((string) preg_replace('/\D/', '', $number))) as $index => $digit) {
            $value = (int) $digit * ($index % 2 === 0 ? 1 : 2);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return $sum % 10 === 0;
    }
}
