<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\ToldApart;
use PHPUnit\Framework\TestCase;

final class ToldApartTest extends TestCase
{
    public function test_only_those_that_share_a_name_are_numbered_and_always_the_same_way(): void
    {
        $names = ['c' => 'Luz', 'a' => 'Luz', 'b' => 'Agua', 'd' => 'Luz'];

        $this->assertSame(['a' => 'Luz (1)', 'b' => 'Agua', 'c' => 'Luz (2)'], ToldApart::names(['c', 'b', 'a'], $names));
        $this->assertSame(['a' => 'Luz'], ToldApart::names(['a', 'a', 'unknown'], $names));
    }

    public function test_the_number_never_makes_one_sound_as_another(): void
    {
        $told = ToldApart::names(['a', 'b', 'c'], ['a' => 'Luz', 'b' => 'Luz', 'c' => 'Luz (1)']);

        $this->assertSame(['a' => 'Luz (2)', 'b' => 'Luz (3)', 'c' => 'Luz (1)'], $told);
    }

    public function test_one_for_another_of_the_same_name_is_a_change(): void
    {
        $names = ['a' => 'Luz', 'b' => 'Luz'];

        $this->assertEquals(new FieldChange('settles_pending', 'Luz (2)', 'Luz (1)'), FieldChange::ofOne('settles_pending', 'b', 'a', $names));
        $this->assertEquals(new FieldChange('settles_pending', 'Luz', null), FieldChange::ofOne('settles_pending', 'a', null, $names));
        $this->assertSame([], FieldChange::real([FieldChange::ofOne('settles_pending', 'a', 'a', $names), FieldChange::ofOne('settles_pending', null, null, $names)]));
    }
}
