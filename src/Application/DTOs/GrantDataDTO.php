<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What is written of a grant, as typed: the service trims and checks it
 */
final readonly class GrantDataDTO
{
    public function __construct(
        public string $granter,
        public string $reference,
        public string $activityId,
        public GrantStatus $status,
        public ?string $purpose = null,
        public ?Money $requested = null,
        public ?Money $granted = null,
        public ?DateTimeImmutable $grantedOn = null,
        public ?DateTimeImmutable $runsFrom = null,
        public ?DateTimeImmutable $runsUntil = null,
        public ?DateTimeImmutable $justifyBy = null,
        public ?string $report = null,
        public ?string $notes = null,
        public GrantBefore $before = new GrantBefore,
    ) {}
}
