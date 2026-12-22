<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * How a payment was made, for those that can have a treasury account of their own. A payment made
 * any other way always goes to «Pendiente de clasificar».
 */
enum PaymentMethod: string
{
    case Cash = 'cash';

    case Transfer = 'transfer';

    case Card = 'card';
}
