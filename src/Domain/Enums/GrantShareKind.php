<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What the part of an entry shared to a grant is for it. Written down rather than worked out from
 * the category, which may be moved to another line later.
 */
enum GrantShareKind: string
{
    /** Income: money of the grant that came in */
    case Received = 'received';
    /** An expense paid with the grant */
    case Spent = 'spent';
    /** An expense too: what was left over, given back */
    case Repaid = 'repaid';

    /**
     * What an entry of a kind may be for a grant; nothing when it only moves money
     *
     * @return list<self>
     */
    public static function of(EntryKind $kind): array
    {
        return match ($kind) {
            EntryKind::Income => [self::Received],
            EntryKind::Expense => [self::Spent, self::Repaid],
            EntryKind::Transfer, EntryKind::Equity => [],
        };
    }
}
