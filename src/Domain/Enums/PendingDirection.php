<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum PendingDirection: string
{
    /** Yet to be collected */
    case Receivable = 'receivable';

    /** Yet to be paid */
    case Payable = 'payable';

    /**
     * The entries that settle it
     */
    public function settledBy(): EntryKind
    {
        return $this === self::Receivable ? EntryKind::Income : EntryKind::Expense;
    }

    public static function of(EntryKind $kind): ?self
    {
        return array_find(self::cases(), static fn (self $direction): bool => $direction->settledBy() === $kind);
    }

    /**
     * What it counts as in the year it is of
     */
    public function categoryType(): CategoryType
    {
        return $this === self::Receivable ? CategoryType::Income : CategoryType::Expense;
    }

    /**
     * What it counts as in the year it is given up: a loss when it will not be collected, and the
     * other way round when it will not be paid
     */
    public function writtenOffTo(): CategoryType
    {
        return $this === self::Receivable ? CategoryType::Expense : CategoryType::Income;
    }
}
