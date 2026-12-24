<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;

/**
 * What somebody says of the entry written from a line of the bank, which already says the day, the
 * amount and the account
 */
final readonly class StatementEntryDTO
{
    /**
     * @param  string|null  $concept  null for the text of the bank
     * @param  string|null  $otherAccountId  the other one of a transfer, whichever way it goes
     * @param  string|null  $settlesPendingId  what it settles; only of one line, never of several at once
     * @param  bool  $settlesWhole  nothing is left of it, though the bank says less
     */
    public function __construct(
        public EntryKind $kind,
        public ?string $concept,
        public ?string $categoryId = null,
        public ?EquityMovement $movement = null,
        public ?string $otherAccountId = null,
        public ?string $activityId = null,
        public ?string $counterparty = null,
        public ?string $notes = null,
        public GrantShareList $grants = new GrantShareList,
        public ?string $settlesPendingId = null,
        public bool $settlesWhole = false,
    ) {}
}
