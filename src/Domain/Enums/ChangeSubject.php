<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a recorded change is of
 */
enum ChangeSubject: string
{
    /** What the first fiscal year opened with; its id is the year's */
    case Opening = 'opening';

    /** The closing of a fiscal year, with its report and its approval */
    case FiscalYear = 'fiscal_year';
    /** Something a closing leaves pending, or what was given up of anything pending */
    case Pending = 'pending';

    /** An entry of the ledger, with its vouchers */
    case Entry = 'entry';

    case Activity = 'activity';

    case Grant = 'grant';

    /** The balance checks of an account; its id is the account's */
    case BalanceCheck = 'balance_check';

    /** The bank statements of an account; its id is the account's */
    case Statement = 'statement';

    /** Every version of a budget; its id is the one of the fiscal year or activity it is of */
    case Budget = 'budget';
}
