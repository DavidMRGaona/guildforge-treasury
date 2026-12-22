<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Unit;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\BudgetStatus;
use Modules\Treasury\Domain\ValueObjects\BudgetLine;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BudgetTest extends TestCase
{
    private const array NAMES = ['rent' => 'Alquiler', 'fees' => 'Cuotas', 'games' => 'Juegos'];

    public function test_nothing_may_be_expected_and_it_is_not_the_same_as_leaving_it_out(): void
    {
        $this->assertSame(0, $this->line('rent', 0)->amount->cents);
        $this->assertSame(BudgetLine::MAX_CENTS, $this->line('rent', BudgetLine::MAX_CENTS)->amount->cents);
        $this->assertNotSame($this->draft($this->line('rent', 0))->fingerprint(self::NAMES), $this->draft()->fingerprint(self::NAMES));
    }

    public function test_what_is_approved_keeps_the_names_of_then(): void
    {
        $approved = $this->draft($this->line('rent', 100))->approved(new DateTimeImmutable('2026-03-14'), ' Acta 3/2026 ', self::NAMES);

        $this->assertSame([BudgetStatus::Approved, '2026-03-14', 'Acta 3/2026', 'Alquiler'], [$approved->status, $approved->assemblyOn?->format('Y-m-d'), $approved->minutes, $approved->lines['rent']->categoryName]);
        // Whatever the category is called now
        $this->assertSame($approved->fingerprint(self::NAMES), $approved->fingerprint(['rent' => 'Otro nombre']));
    }

    public function test_that_of_an_activity_is_fixed(): void
    {
        $draft = new Budget('one', BudgetOwner::activity('conference'), 1, lines: [$this->line('rent', 100)]);
        $fixed = $draft->fixed(self::NAMES);

        $this->assertSame([BudgetStatus::Fixed, null, 'Alquiler'], [$fixed->status, $fixed->minutes, $fixed->lines['rent']->categoryName]);
    }

    /**
     * @return array<string, array{Closure(self): mixed}>
     */
    public static function impossible(): array
    {
        $day = new DateTimeImmutable('2026-03-14');

        return [
            'below zero' => [static fn (self $test): BudgetLine => $test->line('rent', -1)],
            'past the cap' => [static fn (self $test): BudgetLine => $test->line('rent', BudgetLine::MAX_CENTS + 1)],
            'a category twice' => [static fn (self $test): Budget => $test->draft($test->line('rent', 1), $test->line('rent', 2))],
            'approved with no minutes' => [static fn (self $test): Budget => $test->draft($test->line('rent', 1))->approved($day, "\u{00A0}", self::NAMES)],
            'approved with long minutes' => [static fn (self $test): Budget => $test->draft($test->line('rent', 1))->approved($day, str_repeat('ñ', 201), self::NAMES)],
            'approved with a category that has no name' => [static fn (self $test): Budget => $test->draft($test->line('rent', 1))->approved($day, 'Acta', [])],
            'fixed, of a fiscal year' => [static fn (self $test): Budget => $test->draft($test->line('rent', 1))->fixed(self::NAMES)],
            'approved, of an activity' => [static fn (self $test): Budget => (new Budget('one', BudgetOwner::activity('conference'), 1))->approved($day, 'Acta', self::NAMES)],
            'a draft that was approved' => [static fn (self $test): Budget => new Budget('one', BudgetOwner::fiscalYear('year'), 1, assemblyOn: $day, minutes: 'Acta')],
        ];
    }

    /**
     * @param  Closure(self): mixed  $make
     */
    #[DataProvider('impossible')]
    public function test_what_makes_no_sense_is_no_budget(Closure $make): void
    {
        $this->expectException(InvalidArgumentException::class);

        $make($this);
    }

    public function test_what_changes_is_said_by_category(): void
    {
        $before = $this->draft($this->line('rent', 100), $this->line('fees', 500));
        $after = $before->withLines([$this->line('fees', 500), $this->line('games', 0)]);

        $this->assertEquals([new FieldChange('budget_amount', '100', null, 'Alquiler'), new FieldChange('budget_amount', null, '0', 'Juegos')], $before->changesTo($after, self::NAMES));
        $this->assertCount(2, $before->changesTo(null, self::NAMES));
    }

    public function test_its_fingerprint_follows_its_lines_and_the_names_read_with_them(): void
    {
        $budget = $this->draft($this->line('rent', 100), $this->line('fees', 500));

        $this->assertSame($budget->fingerprint(self::NAMES), $this->draft($this->line('fees', 500), $this->line('rent', 100))->fingerprint(self::NAMES));
        $this->assertNotSame($budget->fingerprint(self::NAMES), $this->draft($this->line('rent', 101), $this->line('fees', 500))->fingerprint(self::NAMES));
        $this->assertNotSame($budget->fingerprint(self::NAMES), $budget->fingerprint([...self::NAMES, 'rent' => 'Local']));
    }

    private function line(string $categoryId, int $cents): BudgetLine
    {
        return new BudgetLine($categoryId, Money::fromCents($cents));
    }

    private function draft(BudgetLine ...$lines): Budget
    {
        return new Budget('one', BudgetOwner::fiscalYear('year'), 1, lines: array_values($lines));
    }
}
