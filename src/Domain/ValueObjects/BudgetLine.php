<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * What is expected of a category: nothing at all may be expected too, which is not the same as
 * leaving it out
 */
final readonly class BudgetLine
{
    /** 9.999.999,99 €: a whole year of an association, and still stops a slip of the keys */
    public const int MAX_CENTS = 999_999_999;

    /**
     * @param  string|null  $categoryName  what it was called when the budget was decided; none in a draft
     *
     * @throws InvalidArgumentException when the amount is below zero or past the cap
     */
    public function __construct(
        public string $categoryId,
        public Money $amount,
        public ?string $categoryName = null,
    ) {
        if ($amount->isNegative() || $amount->cents > self::MAX_CENTS) {
            throw new InvalidArgumentException('What is expected of a category goes from zero to the cap');
        }
    }
}
