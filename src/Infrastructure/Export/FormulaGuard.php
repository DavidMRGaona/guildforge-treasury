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

    /** Where a cell starts, once its first spaces and quotes are skipped, and what makes a formula of it */
    private const string IN_CSV = <<<'REGEX'
        /(^|[,;\t\r\n])(?:
            ["']*(?=[=+\-@])                          # right away, any of them
            |[ "']*(?=[=@])                           # after a space, those no text starts with
            |[ "']*(?=[+\-].*[(|!=])                  # after a space, a sign with a call anywhere after it: a cell may hold separators
        )/xs
        REGEX;

    /**
     * For a text of a CSV, which some program may split by another separator than ours: what follows
     * one of them inside the text would be the start of a cell there. Some skip the spaces a cell starts
     * with. After a space, a sign that calls nothing is an amount or a dash ("Luz, -5 €") and stays as it is.
     */
    public static function neutraliseInCsv(string $text): string
    {
        $text = (string) preg_replace(self::IN_CSV, "$0'", $text);

        return preg_match('/^[\t\r]/', $text) === 1 ? "'".$text : $text;
    }
}
