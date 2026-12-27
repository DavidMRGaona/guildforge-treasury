<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Money of a grant that came in or was given back. Below zero when it is a reversal.
 */
final readonly class GrantMovementDTO
{
    /**
     * @param  DateTimeImmutable|null  $on  none for what had come in before the first fiscal year, which is told as one, without a concept
     */
    public function __construct(
        public ?DateTimeImmutable $on,
        public string $concept,
        public GrantShareKind $kind,
        public Money $amount,
    ) {}
}
