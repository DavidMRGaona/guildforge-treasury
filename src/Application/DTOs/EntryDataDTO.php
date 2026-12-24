<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What is written of an entry, as typed: the service trims and checks it
 */
final readonly class EntryDataDTO
{
    /**
     * @param  string|null  $toAccountId  only for a transfer; left out otherwise
     * @param  string|null  $categoryId  left out for a transfer
     * @param  EquityMovement|null  $movement  only for one of equity; left out otherwise
     * @param  string|null  $activityId  only for income and expenses; left out otherwise
     * @param  GrantShareList  $grants  only for income and expenses; left out otherwise
     * @param  string|null  $settlesPendingId  what it settles, only for income and expenses; left out otherwise
     * @param  bool  $settlesWhole  nothing is left of it, though the entry is for less
     */
    public function __construct(
        public EntryKind $kind,
        public DateTimeImmutable $occurredOn,
        public string $accountId,
        public Money $amount,
        public string $concept,
        public ?string $toAccountId = null,
        public ?string $categoryId = null,
        public ?EquityMovement $movement = null,
        public ?string $counterparty = null,
        public ?string $notes = null,
        public ?string $activityId = null,
        public GrantShareList $grants = new GrantShareList,
        public ?string $settlesPendingId = null,
        public bool $settlesWhole = false,
    ) {}
}
