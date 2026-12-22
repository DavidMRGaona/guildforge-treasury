<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;

/**
 * What money is received or spent on («partida»). Income and expense go to a line of the official
 * income statement; a loan, a deposit or money held for others is of equity and goes to none.
 */
final readonly class Category
{
    /**
     * @throws InvalidArgumentException when its line, its kind of equity or its marks do not go
     *                                  with its type, or a reserved one is not as it has to be
     */
    public function __construct(
        public string $id,
        public CatalogueName $name,
        public CategoryType $type,
        public ?ModelLine $line = null,
        public ?EquityKind $equityKind = null,
        public bool $isPrize = false,
        public bool $isActive = true,
        public ?ReservedCategory $reserved = null,
    ) {
        $isEquity = $type === CategoryType::Equity;

        if ($isEquity !== $equityKind instanceof EquityKind) {
            throw new InvalidArgumentException('A category of equity, and only that, says of which kind');
        }

        if ($isEquity ? $line instanceof ModelLine : $line?->takes($type) !== true) {
            throw new InvalidArgumentException('A category of income or expense goes to a line of its type, and one of equity to none');
        }

        if ($isPrize && $type !== CategoryType::Expense) {
            throw new InvalidArgumentException('Only an expense is a prize');
        }

        if ($reserved instanceof ReservedCategory && ($line !== $reserved->line() || ! $isActive)) {
            throw new InvalidArgumentException('A reserved category stays active and on its line');
        }
    }

    /**
     * What tells whether somebody changed it since it was read
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([
            $this->name->value, $this->type->value, $this->line?->value, $this->equityKind?->value, $this->isPrize, $this->isActive,
        ]));
    }
}
