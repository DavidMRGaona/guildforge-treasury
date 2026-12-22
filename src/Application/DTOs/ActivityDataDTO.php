<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\RecordLink;

/**
 * What is written of an activity, as typed: the service trims and checks it
 */
final readonly class ActivityDataDTO
{
    public function __construct(
        public string $name,
        public ?string $description = null,
        public ?DateTimeImmutable $startsOn = null,
        public ?DateTimeImmutable $endsOn = null,
        public ?RecordLink $link = null,
    ) {}
}
