<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;
use Normalizer;

/**
 * What somebody is looked for by in the texts of the treasury: a name, a tax number, a phone or an
 * address. Whole words only, whatever their capitals and accents, and with any space or sign between
 * them. Never logged, nor shown when dumped.
 */
final readonly class SearchedName
{
    /** As long as the name or the address of an account may be */
    public const int MAX_LENGTH = 255;

    private const int MIN_CHARACTERS = 2;

    /** With this many digits, and more of them than letters, it is a number: people write those with dots, hyphens and spaces inside */
    private const int DIGITS_OF_A_NUMBER = 6;

    /** What there may be between two words */
    private const string SIGNS = '(?:[\s\p{Z}\p{P}+]|%20)';

    private function __construct(
        #[\SensitiveParameter] private string $pattern,
    ) {}

    /**
     * @throws InvalidArgumentException when there is too little to look for, or too much
     */
    public static function fromString(#[\SensitiveParameter] string $name): self
    {
        $words = self::words($name);

        if (mb_strlen(implode('', $words)) < self::MIN_CHARACTERS || mb_strlen($name) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A name to look for has from '.self::MIN_CHARACTERS.' letters or digits to '.self::MAX_LENGTH.' characters');
        }

        $digits = (int) preg_match_all('/\d/', $name);
        $isNumber = $digits >= self::DIGITS_OF_A_NUMBER && $digits > preg_match_all('/\p{L}/u', $name);
        $between = $isNumber ? '[\s\p{Z}.\/-]*' : '';
        $patterns = array_map(
            static fn (string $word): string => implode($between, array_map(static fn (string $letter): string => preg_quote($letter, '/').'\p{M}*', mb_str_split($word))),
            $words,
        );

        return new self('/(?<![\p{L}\p{M}\p{N}])'.implode(self::SIGNS.($isNumber ? '{0,3}' : '{1,3}'), $patterns).'(?![\p{L}\p{M}\p{N}])/iu');
    }

    /**
     * Whether it is more than one word: a single one is of too many people to tell anything by itself
     */
    public static function isWhole(#[\SensitiveParameter] string $name): bool
    {
        return count(self::words($name)) > 1;
    }

    public function isIn(#[\SensitiveParameter] string $text): bool
    {
        return preg_match($this->pattern, self::decomposed($text)) === 1;
    }

    /**
     * The text with something else every time it said the name; as it was when it did not
     */
    public function replacedIn(#[\SensitiveParameter] string $text, string $by): string
    {
        $replaced = preg_replace_callback($this->pattern, static fn (): string => $by, self::decomposed($text), count: $times);

        return $times > 0 && is_string($replaced) ? $this->composed($replaced) : $text;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['pattern' => '(hidden)'];
    }

    /**
     * Without their accents, nor the signs around them
     *
     * @return list<string>
     */
    private static function words(#[\SensitiveParameter] string $name): array
    {
        $plain = (string) preg_replace('/\p{M}+/u', '', self::decomposed($name));

        return preg_split('/[^\p{L}\p{N}]+/u', $plain, flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function decomposed(#[\SensitiveParameter] string $text): string
    {
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);

        return $decomposed === false ? $text : $decomposed;
    }

    private function composed(#[\SensitiveParameter] string $text): string
    {
        $composed = Normalizer::normalize($text, Normalizer::FORM_C);

        return $composed === false ? $text : $composed;
    }
}
