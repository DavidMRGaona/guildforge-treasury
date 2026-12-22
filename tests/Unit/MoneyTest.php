<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\Money;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    /**
     * @return array<string, array{string, int|null}>
     */
    public static function typed(): array
    {
        return [
            'whole' => ['12', 1200],
            'comma' => ['12,5', 1250],
            'comma with two' => ['1234,56', 123456],
            'point' => ['12.50', 1250],
            'thousands as written in Spanish' => ['1.234,56', 123456],
            'thousands without decimals' => ['1.234', 123400],
            'many thousands' => ['999.999.999,99', 99_999_999_999],
            'negative' => ['-20,10', -2010],
            'spaces around' => [' 7 ', 700],
            'zero' => ['0', 0],
            'three decimals' => ['1,234', null],
            'wrong thousands' => ['1.23,4', null],
            'English thousands' => ['1,234.50', null],
            'thousands from zero' => ['0.500', null],
            'thousands from zero, below one' => ['0.001', null],
            'negative thousands from zero' => ['-0.500,10', null],
            'thousands padded with a zero' => ['01.234', null],
            'half a euro' => ['0.50', 50],
            'letters' => ['12 €', null],
            'exponent' => ['1e3', null],
            'plus' => ['+3', null],
            'blank' => ['', null],
            'line break' => ["12\n", 1200],
            'past the cap' => ['1000000000', null],
            'far past what an integer holds' => ['99999999999999999999999', null],
        ];
    }

    #[DataProvider('typed')]
    public function test_it_reads_what_a_person_types_in_whole_cents(string $typed, ?int $cents): void
    {
        $this->assertSame($cents, Money::tryParse($typed)?->cents);
    }

    public function test_an_amount_past_the_cap_is_refused(): void
    {
        $this->assertSame(Money::MAX_CENTS, Money::fromCents(Money::MAX_CENTS)->cents);
        $this->assertTrue(Money::fromCents(-Money::MAX_CENTS)->isWithinCap());
        $this->assertFalse(Money::fromCents(Money::MAX_CENTS + 1)->isWithinCap());
    }

    public function test_it_adds_and_subtracts(): void
    {
        $this->assertSame(150, Money::fromCents(100)->plus(Money::fromCents(50))->cents);
        $this->assertSame(-50, Money::fromCents(50)->minus(Money::fromCents(100))->cents);
        $this->assertSame(600, Money::sum([Money::fromCents(100), Money::fromCents(200), Money::fromCents(300)])->cents);
        $this->assertSame(0, Money::sum([])->cents);
    }

    public function test_a_sum_never_turns_into_a_float(): void
    {
        $this->expectException(OverflowException::class);

        Money::fromCents(PHP_INT_MAX)->plus(Money::fromCents(1));
    }

    public function test_a_difference_never_turns_into_a_float(): void
    {
        $this->expectException(OverflowException::class);

        Money::fromCents(PHP_INT_MIN)->minus(Money::fromCents(1));
    }

    public function test_it_is_written_with_the_separators_given(): void
    {
        $this->assertSame('1.234.567,05', Money::fromCents(123456705)->format(',', '.'));
        $this->assertSame('-0,05', Money::fromCents(-5)->format(',', '.'));
        $this->assertSame('-1.234,50', Money::fromCents(-123450)->format(',', '.'));
        $this->assertSame('1234,50', Money::fromCents(123450)->format(',', ''));
    }

    public function test_what_it_writes_it_reads_back(): void
    {
        foreach ([0, 5, -5, 123450, -99_999_999_999] as $cents) {
            $this->assertSame($cents, Money::tryParse(Money::fromCents($cents)->format(',', ''))?->cents);
        }
    }

    public function test_only_more_than_nothing_is_positive(): void
    {
        $this->assertTrue(Money::fromCents(1)->isPositive());
        $this->assertFalse(Money::zero()->isPositive());
        $this->assertFalse(Money::zero()->isNegative());
        $this->assertTrue(Money::fromCents(-1)->isNegative());
    }

    public function test_parse_refuses_what_it_cannot_read(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::parse('doce');
    }
}
