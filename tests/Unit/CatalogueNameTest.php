<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use PHPUnit\Framework\TestCase;

final class CatalogueNameTest extends TestCase
{
    public function test_it_is_kept_without_spaces_around(): void
    {
        $this->assertSame('Caja', CatalogueName::fromString("\u{00A0} Caja ")->value);
    }

    public function test_two_names_are_the_same_whatever_their_capitals(): void
    {
        $this->assertTrue(CatalogueName::fromString('Préstamo ÁVILA')->sameAs(CatalogueName::fromString('préstamo ávila')));
        $this->assertFalse(CatalogueName::fromString('Caja')->sameAs(CatalogueName::fromString('Banco')));
    }

    public function test_a_blank_or_too_long_name_is_refused(): void
    {
        foreach (['', "\u{00A0}", str_repeat('ñ', CatalogueName::MAX_LENGTH + 1)] as $name) {
            try {
                CatalogueName::fromString($name);
                $this->fail('It should be refused');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(CatalogueName::MAX_LENGTH, mb_strlen(CatalogueName::fromString(str_repeat('ñ', CatalogueName::MAX_LENGTH))->value));
    }
}
