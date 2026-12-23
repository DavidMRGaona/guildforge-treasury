<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Modules\Treasury\Application\DTOs\ActivityYearDTO;
use Modules\Treasury\Application\DTOs\SettlementDTO;
use Modules\Treasury\Application\DTOs\SettlementLineDTO;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Support\BudgetTables;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Whatever has no column at some width is told under the name of the category
 */
final class BudgetTablesTest extends ModuleTestCase
{
    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    #[TestWith([1, 0, null])]
    #[TestWith([2, 2, 'below-xl'])]
    #[TestWith([3, 3, 'below-xl'])]
    #[TestWith([4, 0, ''])]
    public function test_the_years_of_an_activity_are_told_at_every_width(int $years, int $columns, ?string $note): void
    {
        $line = new SettlementLineDTO('rent', CategoryType::Expense, ModelLine::OtherCosts, 'Alquiler', null, Money::fromCents(1_000), Money::fromCents(1_100));
        $of = array_map(static fn (int $year): ActivityYearDTO => new ActivityYearDTO('y'.$year, (string) (2024 + $year), Money::zero(), Money::fromCents(100 * $year), ['rent' => Money::fromCents(100 * $year)]), range(1, $years));
        $table = BudgetTables::settlement(new SettlementDTO(new Budget('one', BudgetOwner::activity('conference'), 1), [$line]), $of);
        // The total of income goes first
        $row = $table['rows'][1];
        $notes = array_column($row['notes'], 'class', 'text');

        $this->assertCount($columns + 4, $table['columns']);
        $this->assertCount($columns + 4, $row['cells']);
        $this->assertSame('below-xl', $notes[__('treasury::messages.budgets.table.executed_note', ['percent' => '110'])] ?? null);
        $told = array_filter($notes, static fn (string $text): bool => str_contains($text, '2025: '), ARRAY_FILTER_USE_KEY);
        $this->assertSame($note === null ? [] : [$note], array_values($told));
    }

    public function test_a_year_with_nothing_of_the_category_is_left_out_of_its_note(): void
    {
        $line = new SettlementLineDTO('rent', CategoryType::Expense, ModelLine::OtherCosts, 'Alquiler', null, Money::fromCents(1_000), Money::fromCents(500));
        $year = static fn (string $label, array $of): ActivityYearDTO => new ActivityYearDTO($label, $label, Money::zero(), Money::zero(), $of);
        $table = BudgetTables::settlement(new SettlementDTO(new Budget('one', BudgetOwner::activity('conference'), 1), [$line]), [$year('2025', ['rent' => Money::fromCents(500)]), $year('2026', [])]);
        $told = implode(' ', array_column($table['rows'][1]['notes'], 'text'));

        $this->assertStringContainsString('2025: ', $told);
        $this->assertStringNotContainsString('2026: ', $told);
    }
}
