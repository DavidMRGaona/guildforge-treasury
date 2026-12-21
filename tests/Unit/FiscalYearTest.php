<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FiscalYearTest extends TestCase
{
    public function test_a_year_that_starts_in_january_is_the_calendar_year(): void
    {
        $year = FiscalYear::first('one', new DateTimeImmutable('2027-01-01'), 'ana');

        $this->assertSame('2027', $year->label);
        $this->assertSame('2027-01-01', $year->startsOn->format('Y-m-d'));
        $this->assertSame('2027-12-31', $year->endsOn->format('Y-m-d'));
        $this->assertSame(FiscalYearStatus::Open, $year->status);
        $this->assertSame(1, $year->position);
        $this->assertTrue($year->isFirst());
    }

    public function test_any_other_year_names_the_two_it_crosses(): void
    {
        $year = FiscalYear::first('one', new DateTimeImmutable('2026-09-01'), null);

        $this->assertSame('2026-2027', $year->label);
        $this->assertSame('2027-08-31', $year->endsOn->format('Y-m-d'));
    }

    public function test_twelve_months_end_on_the_last_day_of_february_whatever_the_year(): void
    {
        $this->assertSame('2028-02-29', FiscalYear::first('one', new DateTimeImmutable('2027-03-01'), null)->endsOn->format('Y-m-d'));
        $this->assertSame('2027-02-28', FiscalYear::first('one', new DateTimeImmutable('2026-03-01'), null)->endsOn->format('Y-m-d'));
    }

    public function test_a_year_starts_on_the_first_of_a_month(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FiscalYear::first('one', new DateTimeImmutable('2027-01-02'), null);
    }

    public function test_the_next_one_starts_the_day_after(): void
    {
        $next = FiscalYear::first('one', new DateTimeImmutable('2026-09-01'), null)->next('two', 'ana');

        $this->assertSame('2027-09-01', $next->startsOn->format('Y-m-d'));
        $this->assertSame('2028-08-31', $next->endsOn->format('Y-m-d'));
        $this->assertSame('2027-2028', $next->label);
        $this->assertSame(2, $next->position);
        $this->assertFalse($next->isFirst());
        $this->assertSame(FiscalYearStatus::Open, $next->status);
    }

    public function test_it_is_closed_approved_and_then_final(): void
    {
        $year = FiscalYear::first('one', new DateTimeImmutable('2027-01-01'), null);

        $year->close();
        $this->assertSame(FiscalYearStatus::Closed, $year->status);
        $year->reopen();
        $this->assertSame(FiscalYearStatus::Open, $year->status);
        $year->close();
        $year->approve();
        $this->assertSame(FiscalYearStatus::Approved, $year->status);

        foreach (['close', 'reopen', 'approve'] as $change) {
            $this->assertRefused(FiscalYearRefusal::Approved, $year, $change);
        }
    }

    /**
     * @return array<string, array{FiscalYearStatus, string, FiscalYearRefusal}>
     */
    public static function outOfTurn(): array
    {
        return [
            'reopening an open one' => [FiscalYearStatus::Open, 'reopen', FiscalYearRefusal::NotClosed],
            'approving an open one' => [FiscalYearStatus::Open, 'approve', FiscalYearRefusal::NotClosed],
            'closing a closed one' => [FiscalYearStatus::Closed, 'close', FiscalYearRefusal::NotOpen],
        ];
    }

    #[DataProvider('outOfTurn')]
    public function test_a_change_out_of_turn_is_refused(FiscalYearStatus $status, string $change, FiscalYearRefusal $refusal): void
    {
        $this->assertRefused($refusal, $this->withStatus($status), $change);
    }

    public function test_only_an_open_year_takes_changes(): void
    {
        $this->assertTrue($this->withStatus(FiscalYearStatus::Open)->isOpen());
        $this->assertFalse($this->withStatus(FiscalYearStatus::Closed)->isOpen());
        $this->assertFalse($this->withStatus(FiscalYearStatus::Approved)->isOpen());
    }

    private function withStatus(FiscalYearStatus $status): FiscalYear
    {
        return FiscalYear::restore('one', 1, new DateTimeImmutable('2027-01-01'), $status, null);
    }

    private function assertRefused(FiscalYearRefusal $reason, FiscalYear $year, string $change): void
    {
        try {
            match ($change) {
                'close' => $year->close(),
                'reopen' => $year->reopen(),
                default => $year->approve(),
            };
            $this->fail($change.' should be refused');
        } catch (FiscalYearRefusedException $refused) {
            $this->assertSame($reason, $refused->reason, $change);
        }
    }
}
