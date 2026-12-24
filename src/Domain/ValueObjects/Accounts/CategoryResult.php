<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What there has been of a category in a year. Expenses are told above zero.
 */
final readonly class CategoryResult
{
    /**
     * @param  string  $name  what it was called then
     * @param  Money  $book  what the ledger says, without what settles something pending
     * @param  Money  $adjustments  what is pending, what was given up and what grants are earned of
     */
    public function __construct(
        public string $categoryId,
        public string $name,
        public CategoryType $type,
        public ModelLine $line,
        public Money $book,
        public Money $adjustments,
    ) {}

    public function total(): Money
    {
        return $this->book->plus($this->adjustments);
    }

    /**
     * Income before expenses, each in the order of the official income statement, and then by name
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
            'book_cents' => $this->book->cents, 'adjustments_cents' => $this->adjustments->cents,
        ];
    }

    public static function fromArray(StoredFigures $data): self
    {
        return new self($data->text('category_id'), $data->text('name'), CategoryType::from($data->text('type')), ModelLine::from($data->text('line')), $data->money('book_cents'), $data->money('adjustments_cents'));
    }
}
