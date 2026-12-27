<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\MoneyLeftOver;

/**
 * What is written of a grant, as typed: the service trims and checks it
 */
final readonly class GrantDataDTO
{
    /**
     * @param  MoneyLeftOver|null  $acceptedLeft  what whoever closes it was told would be left over, and took
     */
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
        public ?MoneyLeftOver $acceptedLeft = null,
    ) {}

    /**
     * The same, once whoever closes it takes what is left over
     */
    public function accepting(MoneyLeftOver $left): self
    {
        return clone ($this, ['acceptedLeft' => $left]);
    }
}
