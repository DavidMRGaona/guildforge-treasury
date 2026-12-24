<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\Accounts\PlannedCategory;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What was expected of a category and what there has been. An expense counts as money spent, above
 * zero; it may be below when what was reversed is more than what was spent.
 */
final readonly class SettlementLineDTO
{
    /**
     * @param  string  $name  what the category was called when the budget was decided, or now when it has no line there
     * @param  string|null  $nameNow  only when it is called otherwise now
     * @param  Money|null  $planned  none when the budget leaves it out, or there is no budget
     */
    public function __construct(
        public string $categoryId,
        public CategoryType $type,
        public ModelLine $line,
        public string $name,
        public ?string $nameNow,
        public ?Money $planned,
        public Money $actual,
    ) {}

    /**
     * As the accounts of a closed year keep it: nothing in them is looked up again
     */
    public static function ofAccounts(PlannedCategory $category): self
    {
        return new self($category->categoryId, $category->type, $category->line, $category->name, null, $category->planned, $category->actual);
    }

    /**
     * What there has been over what was expected; nothing was of a category the budget leaves out
     */
    public function difference(): Money
    {
        return $this->actual->minus($this->planned ?? Money::zero());
    }

    /**
     * Where it goes among others: income before expenses, each in the order of the income statement, then by name
     *
     * @return array{int, int, string}
     */
    public function position(): array
    {
        return [(int) ($this->type === CategoryType::Expense), (int) array_search($this->line, ModelLine::cases(), true), mb_strtolower($this->name)];
    }

    /**
     * How much of what was expected there has been, in whole percent rounded down; null when nothing was
     */
    public function executed(): ?int
    {
        return $this->planned?->isPositive() === true ? $this->percent($this->actual->cents, $this->planned->cents) : null;
    }

    /**
     * Rounded down below zero too, with whole numbers only
     */
    private function percent(int $part, int $whole): int
    {
        $percent = intdiv($part * 100, $whole);

        return $part * 100 < $percent * $whole ? $percent - 1 : $percent;
    }
}
