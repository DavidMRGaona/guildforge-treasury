<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

use App\Domain\Payments\PaymentMethod as PaidBy;

/**
 * How a payment was made, for those that can have a treasury account of their own. A payment made
 * any other way always goes to «Pendiente de clasificar».
 */
enum PaymentMethod: string
{
    case Cash = 'cash';

    case Transfer = 'transfer';

    case Card = 'card';

    /**
     * The one a payment of another module was made by; null for any other
     */
    public static function of(PaidBy $method): ?self
    {
        return match ($method) {
            PaidBy::Cash => self::Cash,
            PaidBy::BankTransfer => self::Transfer,
            PaidBy::Card => self::Card,
            PaidBy::Other => null,
        };
    }
}
