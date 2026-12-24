<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What was expected against what there has been («liquidación del presupuesto»), of a year or of an
 * activity, with the version of the budget it was compared with
 */
final readonly class BudgetOutcome
{
    /**
     * @param  int|null  $version  none without a budget
     * @param  DateTimeImmutable|null  $assemblyOn  only for the budget of a year
     * @param  list<PlannedCategory>  $categories
     */
    public function __construct(
        public ?int $version,
        public ?DateTimeImmutable $assemblyOn,
        public ?string $minutes,
        public array $categories,
    ) {}

    /**
     * @return list<PlannedCategory>
     */
    public function of(CategoryType $type): array
    {
        return array_values(array_filter($this->categories, static fn (PlannedCategory $category): bool => $category->type === $type));
    }

    /**
     * Null without a budget
     */
    public function planned(CategoryType $type): ?Money
    {
        return $this->version === null ? null : Money::sum(array_map(static fn (PlannedCategory $category): Money => $category->planned ?? Money::zero(), $this->of($type)));
    }

    public function actual(CategoryType $type): Money
    {
        return Money::sum(array_map(static fn (PlannedCategory $category): Money => $category->actual, $this->of($type)));
    }

    public function inYear(CategoryType $type): Money
    {
        return Money::sum(array_map(static fn (PlannedCategory $category): Money => $category->inYear, $this->of($type)));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'assembly_on' => $this->assemblyOn?->format('Y-m-d'),
            'minutes' => $this->minutes,
            'categories' => array_map(static fn (PlannedCategory $category): array => $category->toArray(), $this->categories),
        ];
    }

    public static function fromArray(StoredFigures $data): self
    {
        $on = $data->textOrNull('assembly_on');

        return new self($data->numberOrNull('version'), $on === null ? null : new DateTimeImmutable($on), $data->textOrNull('minutes'), $data->each('categories', PlannedCategory::fromArray(...)));
    }
}
