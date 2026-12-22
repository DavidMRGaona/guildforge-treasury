<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a balance is not checked, or a check is not deleted
 */
enum BalanceCheckRefusal: string
{
    /** The day has not come yet */
    case FutureDate = 'future_date';

    /** No fiscal year has that day: it is before the first one, or the year is not open yet */
    case NoFiscalYear = 'no_fiscal_year';

    /** A cash box holds what it holds, never less than nothing */
    case CashBelowZero = 'cash_below_zero';

    /** The settings keep it for payments not classified yet: there is no box nor bank behind it */
    case NotARealAccount = 'not_a_real_account';

    /** The ledger says something else than when the balance was compared with it */
    case LedgerChanged = 'ledger_changed';

    /** A check is only deleted while its fiscal year is open */
    case YearNotOpen = 'year_not_open';
}
