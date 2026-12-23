<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Export;

/**
 * Concepts, names and references are written by people: a spreadsheet must never run one as a
 * formula. A text starting with "=", "+", "-", "@", a tab or a carriage return gets a leading
 * single quote.
 */
final class FormulaGuard
{
    public static function neutralise(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }
}
