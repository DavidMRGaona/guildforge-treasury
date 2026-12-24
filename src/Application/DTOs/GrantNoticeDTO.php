<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\GrantNotice;
use Modules\Treasury\Domain\ValueObjects\Money;

final readonly class GrantNoticeDTO
{
    /**
     * @param  list<GrantExpenseDTO>  $expenses  those it is about; none when it is about the whole grant
     * @param  Money|null  $amount  what is too much, for OverGranted and OverCost
     * @param  Money|null  $limit  what it should not go past
     */
    public function __construct(
        public GrantNotice $kind,
        public array $expenses = [],
        public ?Money $amount = null,
        public ?Money $limit = null,
    ) {}
}
