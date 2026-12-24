<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * The days and amounts of a sheet, as Spanish banks write them and as an .xlsx gives its own
 */
final class SheetCells
{
    /** Of a sheet written in English: commas for the thousands, and always two decimals */
    private const string ENGLISH_PATTERN = '/^\d{1,3}(?:,\d{3})+\.\d{2}$/D';

    /**
     * Null when it is not an amount of euros with at most two decimals
     */
    public static function amount(#[\SensitiveParameter] string $written): ?Money
    {
        $text = (string) preg_replace('/[\s\p{Z}]+|€|EUR/iu', '', $written);
        $text = str_replace(["\u{2212}", "\u{2013}"], '-', $text);

        // One sign, before or after, or brackets as accountants write what goes out
        if (preg_match('/^(?:([+-]?)([\d.,]+)|([\d.,]+)-|\(([\d.,]+)\))$/D', $text, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        $digits = $parts[2] ?? $parts[3] ?? $parts[4] ?? '';
        $amount = Money::tryParse(preg_match(self::ENGLISH_PATTERN, $digits) === 1 ? str_replace(',', '', $digits) : $digits);
        $isOut = $parts[1] === '-' || $parts[3] !== null || $parts[4] !== null;

        return $isOut && $amount instanceof Money ? Money::zero()->minus($amount) : $amount;
    }

    /**
     * Day, month and year, in that order, or as an .xlsx and ISO 8601 write them; null for anything else
     */
    public static function day(#[\SensitiveParameter] string $written): ?DateTimeImmutable
    {
        // The time, if any, says nothing here
        $text = (string) preg_replace('/[ T]\d{1,2}:\d{2}(?::\d{2})?$/D', '', trim($written));

        [$year, $month, $day] = match (true) {
            preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $parts) === 1, preg_match('/^(20\d{2})(\d{2})(\d{2})$/D', $text, $parts) === 1 => [(int) $parts[1], (int) $parts[2], (int) $parts[3]],
            preg_match('/^(\d{1,2})([\/.-])(\d{1,2})\2(\d{4}|\d{2})$/D', $text, $parts) === 1 => [(int) $parts[4] + (strlen($parts[4]) === 2 ? 2000 : 0), (int) $parts[3], (int) $parts[1]],
            default => [0, 0, 0],
        };

        return checkdate($month, $day, $year) ? new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day)) : null;
    }
}
