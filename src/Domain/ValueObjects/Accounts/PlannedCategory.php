<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What was expected of a category against what there has been. Expenses are told above zero.
 */
final readonly class PlannedCategory
{
    /**
     * @param  string  $name  what it was called when the budget was decided, or then when the budget leaves it out
     * @param  Money|null  $planned  none when the budget leaves it out, or there is no budget
     * @param  Money  $inYear  what there has been in the year of the accounts
     * @param  Money  $actual  what is compared: that, or all there has been until then for an activity
     */
    public function __construct(
        public string $categoryId,
        public string $name,
        public CategoryType $type,
        public ModelLine $line,
        public ?Money $planned,
        public Money $inYear,
        public Money $actual,
    ) {}

    /**
     * As CategoryResult::position()
     *
     * @return array{int, int, string, string}
     */
    public function position(): array
    {
        return [(int) ($this->type === CategoryType::Expense), (int) array_search($this->line, ModelLine::cases(), true), mb_strtolower($this->name), $this->categoryId];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'category_id' => $this->categoryId, 'name' => $this->name, 'type' => $this->type->value, 'line' => $this->line->value,
            'planned_cents' => $this->planned?->cents, 'in_year_cents' => $this->inYear->cents, 'actual_cents' => $this->actual->cents,
        ];
    }

    public static function fromArray(StoredFigures $data): self
    {
        return new self(
            $data->text('category_id'), $data->text('name'), CategoryType::from($data->text('type')), ModelLine::from($data->text('line')),
            $data->moneyOrNull('planned_cents'), $data->money('in_year_cents'), $data->money('actual_cents'),
        );
    }
}
