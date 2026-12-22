<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\EquityKind;

/**
 * A loan, a deposit or money held for others, still alive when the first fiscal year started, with
 * what was left of it. It belongs to a category of its own, which the ledger's movements follow.
 */
final readonly class EquityPosition
{
    /**
     * @param  string|null  $categoryId  its category; null while it has none
     *
     * @throws InvalidArgumentException when the amount is not above zero or is past the cap
     */
    public function __construct(
        public ?string $categoryId,
        public EquityKind $kind,
        public CatalogueName $name,
        public Money $amount,
    ) {
        if (! $amount->isPositive() || ! $amount->isWithinCap()) {
            throw new InvalidArgumentException('What is left of it is above zero and up to the cap');
        }
    }
}
