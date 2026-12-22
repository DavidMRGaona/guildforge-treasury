<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What there has been of an activity in one fiscal year. Its budget is for all it lasts, so no
 * year is compared with it on its own.
 */
final readonly class ActivityYearDTO
{
    /**
     * @param  array<string, Money>  $byCategory  as the lines of its settlement; those with nothing that year left out
     */
    public function __construct(
        public string $fiscalYearId,
        public string $label,
        public Money $income,
        public Money $expenses,
        public array $byCategory,
    ) {}

    public function result(): Money
    {
        return $this->income->minus($this->expenses);
    }
}
