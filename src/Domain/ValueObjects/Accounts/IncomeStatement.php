<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What there has been in a year, by category: its result («cuenta de resultados»)
 */
final readonly class IncomeStatement
{
    /**
     * @param  list<CategoryResult>  $categories  in their order
     */
    public function __construct(public array $categories) {}

    /**
     * @return list<CategoryResult>
     */
    public function of(CategoryType $type): array
    {
        return array_values(array_filter($this->categories, static fn (CategoryResult $category): bool => $category->type === $type));
    }

    public function total(CategoryType $type): Money
    {
        return Money::sum(array_map(static fn (CategoryResult $category): Money => $category->total(), $this->of($type)));
    }

    /**
     * «Excedente»: income less expenses
     */
    public function surplus(): Money
    {
        return $this->total(CategoryType::Income)->minus($this->total(CategoryType::Expense));
    }

    /**
     * What goes to each line of the official income statement, expenses below zero, in its order
     *
     * @return array<string, Money> by the value of the line
     */
    public function byLine(): array
    {
        $lines = [];

        foreach (ModelLine::cases() as $line) {
            $ofLine = array_filter($this->categories, static fn (CategoryResult $category): bool => $category->line === $line);

            if ($ofLine !== []) {
                $lines[$line->value] = Money::sum(array_map(
                    static fn (CategoryResult $category): Money => $category->type === CategoryType::Expense ? Money::zero()->minus($category->total()) : $category->total(),
                    $ofLine,
                ));
            }
        }

        return $lines;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(static fn (CategoryResult $category): array => $category->toArray(), $this->categories);
    }
}
