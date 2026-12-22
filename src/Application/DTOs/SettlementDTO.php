<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What was expected against what there has been, by category: income first, in the order of the
 * official income statement. Without a budget there is only what there has been, and it is compared
 * with nothing.
 */
final readonly class SettlementDTO
{
    /**
     * @param  Budget|null  $budget  the version it is compared with: the last one approved or fixed
     * @param  list<SettlementLineDTO>  $lines
     */
    public function __construct(
        public ?Budget $budget,
        public array $lines,
    ) {}

    /**
     * @return list<SettlementLineDTO>
     */
    public function of(CategoryType $type): array
    {
        return array_values(array_filter($this->lines, static fn (SettlementLineDTO $line): bool => $line->type === $type));
    }

    /**
     * Null without a budget
     */
    public function planned(CategoryType $type): ?Money
    {
        return $this->budget instanceof Budget
            ? Money::sum(array_map(static fn (SettlementLineDTO $line): Money => $line->planned ?? Money::zero(), $this->of($type)))
            : null;
    }

    public function actual(CategoryType $type): Money
    {
        return Money::sum(array_map(static fn (SettlementLineDTO $line): Money => $line->actual, $this->of($type)));
    }

    /**
     * Income less expenses; null without a budget
     */
    public function plannedResult(): ?Money
    {
        $expenses = $this->planned(CategoryType::Expense);

        return $expenses instanceof Money ? $this->planned(CategoryType::Income)?->minus($expenses) : null;
    }

    public function actualResult(): Money
    {
        return $this->actual(CategoryType::Income)->minus($this->actual(CategoryType::Expense));
    }
}
