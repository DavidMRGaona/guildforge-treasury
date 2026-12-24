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

    /** As ChangedMeanwhile, of a line alone */
    case LineChanged = 'line_changed';

    /** One of its lines goes with the ledger in a fiscal year that is not open */
    case SettledInClosedYear = 'settled_in_closed_year';

    /** The line is discarded, or goes with some entry already */
    case NotPending = 'not_pending';

    /** Its fiscal year is not open */
    case YearNotOpen = 'year_not_open';

    /** An entry is not there, does nothing to the account or goes with another of its lines */
    case EntryUnavailable = 'entry_unavailable';

    /** The entries do not add up to the line */
    case OtherAmount = 'other_amount';

    /** Some of the lines are money in and some money out: they are not filed together */
    case BothWays = 'both_ways';

    /** More lines at once than there may be */
    case TooMany = 'too_many';

    /** An entry written from it cannot be deleted: its year is not open, or a grant does not let it go */
    case EntryStays = 'entry_stays';

    /** A line discarded for another reason says which */
    case NoteNeeded = 'note_needed';
}
