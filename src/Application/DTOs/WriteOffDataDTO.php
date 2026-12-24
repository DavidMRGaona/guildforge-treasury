<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

/**
 * What is written when something pending is given up
 */
final readonly class WriteOffDataDTO
{
    /**
     * @param  string  $fiscalYearId  the open year it counts in
     */
    public function __construct(
        public string $fiscalYearId,
        public string $categoryId,
        public string $reason,
    ) {}
}
