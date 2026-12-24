<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What is written of something a year leaves pending, as typed: the service trims and checks it
 */
final readonly class PendingDataDTO
{
    /**
     * @param  string|null  $grantId  only for something to be paid; left out otherwise
     */
    public function __construct(
        public PendingDirection $direction,
        public string $concept,
        public Money $amount,
        public string $categoryId,
        public ?string $activityId = null,
        public ?string $grantId = null,
    ) {}
}
