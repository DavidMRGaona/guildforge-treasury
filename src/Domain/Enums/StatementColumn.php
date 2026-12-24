<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a column of a sheet with a bank statement holds
 */
enum StatementColumn: string
{
    case Day = 'day';

    case ValueDay = 'value_day';

    /** Up to three: some banks tell a movement in several columns */
    case Text = 'text';

    /** With its sign; or else a charge and a credit apart */
    case Amount = 'amount';

    case Charge = 'charge';

    case Credit = 'credit';

    case Balance = 'balance';
}
