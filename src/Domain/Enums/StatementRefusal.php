<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why something is not done with a bank statement or with its lines
 */
enum StatementRefusal: string
{
    /** Only a bank gives statements */
    case NotABank = 'not_a_bank';

    /** Where payments wait to be looked at: nothing behind it */
    case NotARealAccount = 'not_a_real_account';

    case AccountOff = 'account_off';

    case NoFiscalYear = 'no_fiscal_year';

    /** The file says it is of another account of the treasury */
    case OtherAccount = 'other_account';

    /** The file is of an account that is not known: somebody has to say it is this one */
    case UnknownAccount = 'unknown_account';

    /** Which column holds what has to be chosen */
    case ColumnsNeeded = 'columns_needed';

    /** Every movement was imported already, or is of a year that takes none */
    case NothingNew = 'nothing_new';

    /** Some of its lines are of a fiscal year already approved, where they are only discarded */
    case ApprovedYear = 'approved_year';

    /** Somebody changed it since it was read */
    case ChangedMeanwhile = 'changed_meanwhile';

    /** A line discarded for another reason says which */
    case NoteNeeded = 'note_needed';
}
