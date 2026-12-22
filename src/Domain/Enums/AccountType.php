<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Where the money is
 */
enum AccountType: string
{
    case Cash = 'cash';

    case Bank = 'bank';

    /**
     * A bank may lend for a while; a cash box holds what it holds
     */
    public function canBeOverdrawn(): bool
    {
        return $this === self::Bank;
    }
}
