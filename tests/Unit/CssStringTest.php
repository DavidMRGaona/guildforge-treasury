<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use Modules\Treasury\Filament\Support\CssString;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CssStringTest extends TestCase
{
    #[TestWith(['Asociación de ejemplo · 2026', '"Asociación de ejemplo · 2026"'])]
    #[TestWith(['La "peña"', '"La \22 peña\22 "'])]
    #[TestWith(['</style><script>', '"\3C \2F style\3E \3C script\3E "'])]
    #[TestWith(["a\\\nb{}", '"a\5C \A b\7B \7D "'])]
    #[TestWith([']', '"\5D "'])]
    public function test_nothing_in_it_ends_the_string_nor_the_style(string $text, string $quoted): void
    {
        $this->assertSame($quoted, CssString::quoted($text));
    }
}
