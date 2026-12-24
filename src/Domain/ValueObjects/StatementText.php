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

    /** Wherever an IBAN may begin, even inside another word, with as much after it as the longest one takes */
    private const string IBAN_PATTERN = '/(?=([A-Z]{2}\d{2}(?: ?[A-Z0-9]){11,30}))/i';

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
        return array_column(self::ibansAt($text), 'iban');
    }

    private static function masked(#[\SensitiveParameter] string $text): string
    {
        // From the last one, so the places of the others stay
        foreach (array_reverse(self::ibansAt($text)) as $found) {
            $text = substr_replace($text, $found['iban']->masked(), $found['at'], $found['length']);
        }

        $text = (string) preg_replace(self::ACCOUNT_PATTERN, '•••• $1', $text);

        return (string) preg_replace_callback(
            self::CARD_PATTERN,
            static fn (array $match): string => self::isCard($match[0]) ? '•••• '.$match[2] : $match[0],
            $text,
        );
    }

    /**
     * Every IBAN and where it is, in bytes: each place where one may begin is tried, since what comes
     * before one, another included, may look like the beginning of a longer one
     *
     * @return list<array{iban: Iban, at: int, length: int}>
     */
    private static function ibansAt(#[\SensitiveParameter] string $text): array
    {
        preg_match_all(self::IBAN_PATTERN, $text, $places, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $found = [];
        $next = 0;

        foreach ($places as [, [$candidate, $at]]) {
            $length = $at < $next ? null : self::ibanLength($candidate);

            if ($length !== null) {
                $found[] = ['iban' => Iban::fromString(substr($candidate, 0, $length)), 'at' => $at, 'length' => $length];
                $next = $at + $length;
            }
        }

        return $found;
    }

    /**
     * How much of a text is an IBAN: the words after one in groups look like more of it, so the
     * longest beginning that is one. A Spanish one has always the same length, so it ends there
     * whatever follows it.
     */
    private static function ibanLength(#[\SensitiveParameter] string $text): ?int
    {
        for ($length = strlen($text); $length >= self::IBAN_MIN_LENGTH; $length--) {
            $candidate = substr($text, 0, $length);
            $isWhole = stripos($text, 'ES') === 0 || ! ctype_alnum($text[$length] ?? ' ');

            if ($isWhole && ! str_ends_with($candidate, ' ') && Iban::isValid($candidate)) {
                return $length;
            }
        }

        return null;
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
