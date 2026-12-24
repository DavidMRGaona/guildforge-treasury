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

    /**
     * For a text of a CSV, which some program may split by another separator than ours: what follows
     * one of them inside the text would be the start of a cell there. Some skip the spaces a cell starts
     * with. After a space, a sign is only an amount or a list ("Luz, -5 €"), and stays as it is.
     */
    public static function neutraliseInCsv(string $text): string
    {
        $text = preg_match('/^ +[=@]/', $text) === 1 ? "'".$text : self::neutralise($text);

        return (string) preg_replace('/([,;\t\r\n](?:["\']*(?=[=+\-@])|[ "\']*(?=[=@])))/', "$1'", $text);
    }
}
