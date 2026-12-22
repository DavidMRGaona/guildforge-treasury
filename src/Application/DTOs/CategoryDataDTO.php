<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\ModelLine;

/**
 * What is written of a category, as typed: the service trims and checks it
 */
final readonly class CategoryDataDTO
{
    /**
     * @param  ModelLine|null  $line  left out for one of equity
     * @param  EquityKind|null  $equityKind  only for one of equity; left out otherwise
     * @param  bool  $isPrize  only for an expense; left out otherwise
     */
    public function __construct(
        public string $name,
        public CategoryType $type,
        public ?ModelLine $line = null,
        public ?EquityKind $equityKind = null,
        public bool $isPrize = false,
        public bool $isActive = true,
    ) {}
}
