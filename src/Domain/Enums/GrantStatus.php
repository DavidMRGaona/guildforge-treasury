<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Where a grant is, from asking for it to closing it. It may go back, to correct it.
 */
enum GrantStatus: string
{
    case Requested = 'requested';
    case Granted = 'granted';
    /** Its justification has been presented: what it was spent on does not change any more */
    case Justified = 'justified';
    case Closed = 'closed';
    case Rejected = 'rejected';

    /**
     * Whether money of the ledger may be shared to it that way, changed or taken out. What is left
     * to receive often comes after the justification, and what is left over is repaid then.
     */
    public function takes(GrantShareKind $kind): bool
    {
        return match ($this) {
            self::Granted => true,
            self::Justified => $kind !== GrantShareKind::Spent,
            self::Requested, self::Closed, self::Rejected => false,
        };
    }

    /**
     * Whether somebody decided to give it, so it has an amount and a day
     */
    public function wasGranted(): bool
    {
        return in_array($this, [self::Granted, self::Justified, self::Closed], true);
    }

    /**
     * Those of a grant somebody decided to give
     *
     * @return list<self>
     */
    public static function awarded(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $status): bool => $status->wasGranted()));
    }

    /**
     * Nothing else is expected of it
     */
    public function isOver(): bool
    {
        return $this === self::Closed || $this === self::Rejected;
    }

    /**
     * @return list<self>
     */
    public static function over(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $status): bool => $status->isOver()));
    }

    /**
     * Those that take money shared that way
     *
     * @return list<self>
     */
    public static function taking(GrantShareKind $kind): array
    {
        return array_values(array_filter(self::cases(), static fn (self $status): bool => $status->takes($kind)));
    }
}
