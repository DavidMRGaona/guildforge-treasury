<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

/**
 * Another grant for the same activity
 */
final readonly class OtherGrantDTO
{
    public function __construct(
        public string $label,
        public GrantFiguresDTO $figures,
    ) {}
}
