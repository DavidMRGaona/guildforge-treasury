<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What is written of a reversal; its kind, account and category are those of what it undoes
 */
final readonly class ReversalDataDTO
{
    /**
     * @param  GrantShareList|null  $grants  what it undoes of each grant; null for what ReversalOptionsDTO proposes
     */
    public function __construct(
        public DateTimeImmutable $occurredOn,
        public Money $amount,
        public string $concept,
        public string $notes,
        public ?GrantShareList $grants = null,
    ) {}
}
