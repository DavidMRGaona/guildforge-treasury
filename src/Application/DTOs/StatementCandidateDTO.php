<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * An entry of the ledger that may be what a line of the bank says
 */
final readonly class StatementCandidateDTO
{
    /**
     * @param  Money  $effect  what it does to the account of the line
     */
    public function __construct(
        public string $entryId,
        public DateTimeImmutable $on,
        public string $concept,
        public Money $effect,
    ) {}
}
