<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\Iban;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IbanTest extends TestCase
{
    public function test_it_is_kept_without_spaces_and_in_capitals(): void
    {
        $this->assertSame('ES9121000418450200051332', Iban::fromString(' es91 2100 0418 4502 0005 1332 ')->value);
    }

    public function test_it_is_masked_but_for_its_country_and_last_four(): void
    {
        $this->assertSame('ES•• •••• 1332', Iban::fromString('ES91 2100 0418 4502 0005 1332')->masked());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalid(): array
    {
        return [
            'blank' => [''],
            'wrong control digits' => ['ES9021000418450200051332'],
            'a digit changed' => ['ES9121000418450200051333'],
            'too short' => ['ES91'],
            'Spanish with a digit missing' => ['ES912100041845020005133'],
            'no country' => ['9121000418450200051332'],
            'symbols' => ['ES91-2100-0418-4502-0005-1332'],
        ];
    }

    #[DataProvider('invalid')]
    public function test_a_number_that_is_not_an_iban_is_refused(string $typed): void
    {
        $this->assertFalse(Iban::isValid($typed));
        $this->expectException(InvalidArgumentException::class);

        Iban::fromString($typed);
    }

    public function test_one_of_another_country_is_taken(): void
    {
        $this->assertTrue(Iban::isValid('DE89370400440532013000'));
    }
}
