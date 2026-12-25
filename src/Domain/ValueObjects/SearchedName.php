<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;
use Modules\Treasury\Domain\Exceptions\UnreadableTextException;
use Normalizer;

/**
 * What somebody is looked for by in the texts of the treasury: a name, a tax number, a phone or an
 * address. Whole words only and in their order, whatever their capitals and accents, with any space
 * or sign between them and also as a link writes them. An address is looked for as it is, and never
 * inside a longer one. Never logged, nor shown when dumped.
 */
final readonly class SearchedName
{
    /** As long as the name or the address of an account may be */
    public const int MAX_LENGTH = 255;

    private const int MIN_CHARACTERS = 2;

    /** With this many digits, and more of them than letters, it is a number: people write those with dots, hyphens and spaces inside */
    private const int DIGITS_OF_A_NUMBER = 6;

    /** A space or a sign as a link writes it */
    private const string ESCAPED = '%(?:2[0-9A-F]|3[A-F]|40|5[B-F]|7[B-E])';

    /** How a letter with an accent starts, or an accent apart */
    private const string ESCAPED_LETTER = '%(?:C[3-9A-F]|D)';

    private const string SPACES = '(?:[\s\p{Z}]++|%20)*+';

    /**
     * What there may be between two words: any space, and up to three signs. Nothing fits it in two
     * ways, nor is given back once taken, or a text full of spaces could not be looked into
     */
    private const string BETWEEN = self::SPACES.'(?:(?:(?!%20)'.self::ESCAPED.'|(?!'.self::ESCAPED.'|'.self::ESCAPED_LETTER.')[\p{P}\p{S}])'.self::SPACES.'){0,3}+';

    /** Where a word starts, and where it ends: the next letter may have an accent a link escapes */
    private const string START = '(?:(?<![\p{L}\p{M}\p{N}])|(?<='.self::ESCAPED.'))';

    private const string END = '(?![\p{L}\p{M}\p{N}]|'.self::ESCAPED_LETTER.')';

    /** With an accent, the letters of Latin alphabets go from the first of these to the last */
    private const array ACCENTED = [0xC0, 0x17F];

    private function __construct(
        #[\SensitiveParameter] private string $pattern,
    ) {}

    /**
     * @throws InvalidArgumentException when there is too little to look for, or too much
     */
    public static function fromString(#[\SensitiveParameter] string $name): self
    {
        if (preg_match('/^[^\s@]+@[^\s@]+$/u', trim($name)) === 1 && mb_strlen($name) <= self::MAX_LENGTH) {
            return self::address($name);
        }

        $words = self::words($name);

        if (mb_strlen(implode('', $words)) < self::MIN_CHARACTERS || mb_strlen($name) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A name to look for has from '.self::MIN_CHARACTERS.' letters or digits to '.self::MAX_LENGTH.' characters');
        }

        $digits = (int) preg_match_all('/\d/', $name);
        $isNumber = $digits >= self::DIGITS_OF_A_NUMBER && $digits > preg_match_all('/\p{L}/u', $name);
        $inside = $isNumber ? '[\s\p{Z}.\/-]*+' : '';
        // Something at least between two words, but for the groups of a number
        $between = ($isNumber ? '' : '(?=[^\p{L}\p{M}\p{N}])').self::BETWEEN;
        $patterns = array_map(static fn (string $word): string => implode($inside, array_map(self::letter(...), mb_str_split($word))), $words);

        return new self('/'.self::START.implode($between, $patterns).self::END.'/iu');
    }

    /**
     * Any address an account or a request may have, however few letters there are in it
     */
    public static function address(#[\SensitiveParameter] string $address): self
    {
        $written = str_replace('@', '(?:@|%40)', preg_quote(self::decomposed(trim($address)), '/'));

        return new self('/(?:(?<![\p{L}\p{M}\p{N}._%+-])|(?<='.self::ESCAPED.'))'.$written.'(?![\p{L}\p{M}\p{N}_]|[.-][\p{L}\p{N}])/iu');
    }

    public function isIn(#[\SensitiveParameter] string $text): bool
    {
        $found = preg_match($this->pattern, self::decomposed($text));

        return $found === false ? throw $this->unreadable() : $found === 1;
    }

    /**
     * The text around the first time it says the name, for one too long to be shown whole
     */
    public function excerptOf(#[\SensitiveParameter] string $text, int $around): string
    {
        $decomposed = self::decomposed($text);

        if (preg_match($this->pattern, $decomposed, $found, PREG_OFFSET_CAPTURE) !== 1) {
            return $text;
        }

        [$said, $at] = $found[0];
        $before = self::composed(substr($decomposed, 0, $at));
        $after = self::composed(substr($decomposed, $at + strlen($said)));

        return (mb_strlen($before) > $around ? '…'.mb_substr($before, -$around) : $before)
            .self::composed($said)
            .(mb_strlen($after) > $around ? mb_substr($after, 0, $around).'…' : $after);
    }

    /**
     * The text with something else every time it said the name; as it was when it did not
     */
    public function replacedIn(#[\SensitiveParameter] string $text, string $by): string
    {
        $replaced = preg_replace_callback($this->pattern, static fn (): string => $by, self::decomposed($text), count: $times);

        if ($replaced === null) {
            throw $this->unreadable();
        }

        return $times > 0 ? $this->composed($replaced) : $text;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['pattern' => '(hidden)'];
    }

    private function unreadable(): UnreadableTextException
    {
        return UnreadableTextException::because(preg_last_error_msg());
    }

    /**
     * A letter with any accent or none, also as a link writes it
     */
    private static function letter(string $letter): string
    {
        $escaped = [];

        foreach (preg_match('/^[a-z]$/i', $letter) === 1 ? range(...self::ACCENTED) : [] as $code) {
            $accented = mb_chr($code, 'UTF-8');

            if (mb_strtolower(mb_substr(self::decomposed($accented), 0, 1)) === mb_strtolower($letter)) {
                $escaped[] = rawurlencode($accented);
            }
        }

        $plain = preg_quote($letter, '/').'(?:\p{M}++|%CC%[89AB][0-9A-F])*+';

        return $escaped === [] ? $plain : '(?:'.$plain.'|'.implode('|', $escaped).')';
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
