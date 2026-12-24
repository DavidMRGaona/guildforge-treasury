<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

/**
 * A text for the `content` of a style sheet. HTML escaping does nothing inside a `<style>`, so all
 * but letters, digits and harmless signs goes as its code: it can neither end the string nor the tag.
 */
final class CssString
{
    public static function quoted(string $text): string
    {
        return '"'.preg_replace_callback('/[^\p{L}\p{N} .,:·()-]/u', static fn (array $sign): string => sprintf('\\%X ', mb_ord($sign[0])), mb_scrub($text)).'"';
    }
}
