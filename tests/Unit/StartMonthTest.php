<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use PHPUnit\Framework\TestCase;

final class StartMonthTest extends TestCase
{
    public function test_the_first_year_starts_from_five_years_back_to_the_next_one(): void
    {
        $starts = StartMonth::of(1)->firstYearStarts(new DateTimeImmutable('2026-12-22'));

        $this->assertSame(
            ['2021-01-01', '2022-01-01', '2023-01-01', '2024-01-01', '2025-01-01', '2026-01-01', '2027-01-01'],
            array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d'), $starts),
        );
    }

    public function test_the_year_under_way_depends_on_the_month(): void
    {
        $september = StartMonth::of(9);

        $this->assertSame('2025-09-01', $september->yearUnderWay(new DateTimeImmutable('2026-08-31'))->format('Y-m-d'));
        $this->assertSame('2026-09-01', $september->yearUnderWay(new DateTimeImmutable('2026-09-01'))->format('Y-m-d'));
        $this->assertSame('2026-09-01', $september->yearUnderWay(new DateTimeImmutable('2027-01-15'))->format('Y-m-d'));
    }

    public function test_there_is_no_other_month(): void
    {
        foreach ([0, 13, -1] as $month) {
            try {
                StartMonth::of($month);
                $this->fail($month.' should be refused');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
