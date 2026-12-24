<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Modules\Treasury\Application\DTOs\ActivitySettlementDTO;
use Modules\Treasury\Application\DTOs\ActivityYearDTO;
use Modules\Treasury\Application\DTOs\SettlementDTO;
use Modules\Treasury\Application\DTOs\SettlementLineDTO;
use Modules\Treasury\Application\Services\SettlementServiceInterface;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Repositories\AnnualAccountsRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\Accounts\PlannedCategory;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

final readonly class SettlementService implements SettlementServiceInterface
{
    public function __construct(
        private BudgetRepositoryInterface $budgets,
        private AnnualAccountsRepositoryInterface $accounts,
    ) {}

    public function ofYear(string $fiscalYearId): SettlementDTO
    {
        $accounts = $this->accounts->of($fiscalYearId);

        // Once closed, what it was closed with: the catalogues may have changed since
        if ($accounts instanceof AnnualAccounts) {
            return new SettlementDTO($this->budgets->currentOf(BudgetOwner::fiscalYear($fiscalYearId)), array_map(static fn (PlannedCategory $category): SettlementLineDTO => new SettlementLineDTO(
                categoryId: $category->categoryId,
                type: $category->type,
                line: $category->line,
                name: $category->name,
                nameNow: null,
                planned: $category->planned,
                actual: $category->actual,
            ), $accounts->budget->categories));
        }

        return $this->settlement(BudgetOwner::fiscalYear($fiscalYearId), $this->sums('fiscal_year_id', $fiscalYearId)[$fiscalYearId] ?? []);
    }

    public function ofActivity(string $activityId): ActivitySettlementDTO
    {
        $byYear = $this->sums('activity_id', $activityId);
        $cents = [];

        foreach ($byYear as $sums) {
            foreach ($sums as $categoryId => $sum) {
                $cents[$categoryId] = ($cents[$categoryId] ?? 0) + $sum;
            }
        }

        $total = $this->settlement(BudgetOwner::activity($activityId), $cents);
        $years = [];

        foreach (TreasuryFiscalYearModel::query()->whereKey(array_keys($byYear))->orderBy('position')->get() as $year) {
            $years[] = $this->year($year, $total, $byYear[$year->id]);
        }

        return new ActivitySettlementDTO($total, $years);
    }

    /**
     * @param  array<string, int>  $cents  what the entries do, by category
     */
    private function settlement(BudgetOwner $owner, array $cents): SettlementDTO
    {
        $budget = $this->budgets->currentOf($owner);
        $planned = $budget->lines ?? [];
        $lines = [];

        foreach (TreasuryCategoryModel::query()->whereKey(array_keys([...$planned, ...$cents]))->get() as $category) {
            $type = CategoryType::from($category->type);
            $name = $planned[$category->id]->categoryName ?? $category->name;
            $lines[] = new SettlementLineDTO(
                categoryId: $category->id,
                type: $type,
                line: ModelLine::from((string) $category->model_line),
                name: $name,
                nameNow: $name === $category->name ? null : $category->name,
                planned: $planned[$category->id]->amount ?? null,
                actual: $this->actual($type, $cents[$category->id] ?? 0),
            );
        }

        usort($lines, static fn (SettlementLineDTO $one, SettlementLineDTO $other): int => $one->position() <=> $other->position());

        return new SettlementDTO($budget, $lines);
    }

    /**
     * @param  array<string, int>  $cents
     */
    private function year(TreasuryFiscalYearModel $year, SettlementDTO $total, array $cents): ActivityYearDTO
    {
        [$income, $expenses, $byCategory] = [Money::zero(), Money::zero(), []];

        foreach ($total->lines as $line) {
            if (isset($cents[$line->categoryId])) {
                $actual = $this->actual($line->type, $cents[$line->categoryId]);
                $byCategory[$line->categoryId] = $actual;
                $income = $line->type === CategoryType::Income ? $income->plus($actual) : $income;
                $expenses = $line->type === CategoryType::Expense ? $expenses->plus($actual) : $expenses;
            }
        }

        return new ActivityYearDTO($year->id, $year->label, $income, $expenses, $byCategory);
    }

    /**
     * What is spent is told above zero
     */
    private function actual(CategoryType $type, int $cents): Money
    {
        return $type === CategoryType::Expense ? Money::zero()->minus(Money::fromCents($cents)) : Money::fromCents($cents);
    }

    /**
     * What the entries do, by fiscal year and category. In a fiscal year, only what counts in its result:
     * what settles something pending counted already. Of an activity, all that was collected and paid.
     *
     * @return array<string, array<string, int>>
     */
    private function sums(string $column, string $id): array
    {
        $sums = [];
        $rows = TreasuryEntryModel::query()->toBase()
            ->where($column, $id)
            ->whereIn('kind', [EntryKind::Income->value, EntryKind::Expense->value])
            ->groupBy('fiscal_year_id', 'category_id')
            ->select('fiscal_year_id', 'category_id')
            ->selectRaw($column === 'fiscal_year_id' ? 'sum(effect_cents - settled_cents) as cents' : 'sum(effect_cents) as cents')
            ->get();

        foreach ($rows as $row) {
            $sums[(string) $row->fiscal_year_id][(string) $row->category_id] = (int) $row->cents;
        }

        return $sums;
    }
}
