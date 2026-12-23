<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\ActivityYearDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\DTOs\SettlementDTO;
use Modules\Treasury\Application\DTOs\SettlementLineDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\ModuleTestCase;

final class SettlementServiceTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $first;

    private FiscalYear $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->first = $this->firstYear('2025-01-01');
        $this->second = app(FiscalYearServiceInterface::class)->openNext(null);
    }

    public function test_without_an_approved_budget_there_is_only_what_there_has_been(): void
    {
        $this->aDraft(BudgetOwner::fiscalYear($this->second->id));
        $this->anEntry(EntryKind::Income, 10_000);
        $settlement = $this->ofYear($this->second);

        $this->assertNull($settlement->budget);
        $this->assertSame([['Donaciones', null, 10_000]], $this->lines($settlement));
        $this->assertNull($settlement->planned(CategoryType::Income));
        $this->assertNull($settlement->plannedResult());
        $this->assertSame(10_000, $settlement->actualResult()->cents);
    }

    public function test_it_compares_with_the_last_version_approved_what_is_in_the_year(): void
    {
        $owner = BudgetOwner::fiscalYear($this->second->id);
        $this->aDraft($owner, ['Donaciones' => 1]);
        $this->approveBudget($this->second);
        $this->aDraft($owner, ['Seguros' => 9_000, 'Alquiler del local' => 30_000, 'Donaciones' => 50_000]);
        $this->approveBudget($this->second);

        $this->anEntry(EntryKind::Income, 20_000);
        $this->anEntry(cents: 33_000);
        $this->anEntry(cents: 1_500, categoryId: $this->usual('Comisiones bancarias'));
        // Of the year before, and what is neither income nor expense
        $this->anEntry(cents: 99_900, on: '2025-02-01');
        $this->anEntry(EntryKind::Transfer, 700, toAccountId: $this->anAccount('Caja')->id);
        $this->anEntry(EntryKind::Equity, 800, categoryId: $this->anEquityCategory()->id, movement: EquityMovement::LoanReceived);
        $settlement = $this->ofYear($this->second);

        // Income first, each in the order of the income statement and then by name
        $this->assertSame([
            ['Donaciones', 50_000, 20_000],
            ['Alquiler del local', 30_000, 33_000],
            ['Comisiones bancarias', null, 1_500],
            ['Seguros', 9_000, 0],
        ], $this->lines($settlement));
        $this->assertSame([-30_000, 3_000, 1_500, -9_000], array_map(static fn (SettlementLineDTO $line): int => $line->difference()->cents, $settlement->lines));
        $this->assertSame([40, 110, null, 0], array_map(static fn (SettlementLineDTO $line): ?int => $line->executed(), $settlement->lines));
        $this->assertSame([2, 11_000, -14_500], [$settlement->budget?->version, $settlement->plannedResult()?->cents, $settlement->actualResult()->cents]);
    }

    public function test_a_category_renamed_since_is_told_by_the_name_approved(): void
    {
        $this->aDraft(BudgetOwner::fiscalYear($this->second->id));
        $this->approveBudget($this->second);
        $this->editCategory($this->usual('Donaciones'), new CategoryDataDTO('Regalos', CategoryType::Income, ModelLine::GrantsAndDonations));
        $lines = $this->ofYear($this->second)->lines;

        $this->assertSame([['Donaciones', 'Regalos'], ['Alquiler del local', null]], array_map(static fn (SettlementLineDTO $line): array => [$line->name, $line->nameNow], $lines));
    }

    public function test_a_reversal_takes_from_the_year_it_is_in_and_never_from_the_approved_one(): void
    {
        $activity = $this->anActivity();
        $entry = $this->anEntry(cents: 5_000, on: '2025-02-01', activityId: $activity->id);
        $this->anEntry(cents: 2_000, on: '2026-02-01', categoryId: $this->usual('Seguros'), activityId: $activity->id);
        $this->approved($this->first);
        $before = $this->ofYear($this->first);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-02-01'), Money::fromCents(1_000), 'Contraasiento', 'De más'));

        $this->assertEquals($before, $this->ofYear($this->first));
        $this->assertSame([['Alquiler del local', null, -1_000], ['Seguros', null, 2_000]], $this->lines($this->ofYear($this->second)));

        $of = app(SettlementServiceInterface::class)->ofActivity($activity->id);
        $this->assertSame([['Alquiler del local', null, 4_000], ['Seguros', null, 2_000]], $this->lines($of->total));
        $this->assertSame([['2025', -5_000], ['2026', -1_000]], array_map(static fn (ActivityYearDTO $year): array => [$year->label, $year->result()->cents], $of->years));
        $this->assertSame([5_000], array_values(array_map(static fn (Money $money): int => $money->cents, $of->years[0]->byCategory)));
    }

    public function test_an_activity_is_compared_whole_with_what_was_fixed(): void
    {
        $activity = $this->anActivity();
        $this->aDraft(BudgetOwner::activity($activity->id), ['Alquiler del local' => 6_000, 'Donaciones' => 0]);
        $this->fixBudget($activity);
        $this->anEntry(cents: 2_500, on: '2025-02-01', activityId: $activity->id);
        $this->anEntry(cents: 2_500, on: '2026-02-01', activityId: $activity->id);
        $this->anEntry(cents: 99_900);
        $of = app(SettlementServiceInterface::class)->ofActivity($activity->id);

        $this->assertSame([['Donaciones', 0, 0], ['Alquiler del local', 6_000, 5_000]], $this->lines($of->total));
        $this->assertSame([null, 83], array_map(static fn (SettlementLineDTO $line): ?int => $line->executed(), $of->total->lines));
        $this->assertCount(2, $of->years);
    }

    #[TestWith([1, 3, 33])]
    #[TestWith([-1, 3, -34])]
    #[TestWith([-3, 3, -100])]
    #[TestWith([200, 100, 200])]
    public function test_the_percentage_is_rounded_down(int $actual, int $planned, int $percent): void
    {
        $line = new SettlementLineDTO('one', CategoryType::Expense, ModelLine::OtherCosts, 'Seguros', null, Money::fromCents($planned), Money::fromCents($actual));

        $this->assertSame($percent, $line->executed());
    }

    private function ofYear(FiscalYear $year): SettlementDTO
    {
        return app(SettlementServiceInterface::class)->ofYear($year->id);
    }

    /**
     * @return list<array{string, int|null, int}>
     */
    private function lines(SettlementDTO $settlement): array
    {
        return array_map(static fn (SettlementLineDTO $line): array => [$line->name, $line->planned?->cents, $line->actual->cents], $settlement->lines);
    }
}
