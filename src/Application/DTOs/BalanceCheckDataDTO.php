<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What is written of a balance check, as typed: the service trims and checks it
 */
final readonly class BalanceCheckDataDTO
{
    /**
     * @param  Money  $real  what the account really held at the end of the day
     */
    public function __construct(
        public string $accountId,
        public DateTimeImmutable $checkedOn,
        public Money $real,
        public ?string $note = null,
    ) {}
}
