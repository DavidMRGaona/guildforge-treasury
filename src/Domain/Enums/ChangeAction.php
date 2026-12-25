<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum ChangeAction: string
{
    case Created = 'created';

    case Updated = 'updated';

    case Deleted = 'deleted';

    /** Only its vouchers, which change in any fiscal year */
    case VouchersUpdated = 'vouchers_updated';

    case Archived = 'archived';

    case Recovered = 'recovered';

    case Approved = 'approved';

    case Fixed = 'fixed';
    /** A fiscal year, with a copy of its accounts */
    case Closed = 'closed';
    /** A fiscal year, without that copy any more */
    case Reopened = 'reopened';
    /** The report of the accounts of a fiscal year */
    case ReportWritten = 'report_written';

    /** Somebody took a name out of what it says, or of what its history said */
    case NameRemoved = 'name_removed';

    /** Something pending was given up */
    case WrittenOff = 'written_off';

    case WriteOffUndone = 'write_off_undone';

    /** Written by a payment of another module, by nobody */
    case Entered = 'entered';

    /** Its source changed it */
    case Followed = 'followed';

    /** Its source changed it, and no year takes the correction yet */
    case ChangeWaits = 'change_waits';

    /** Somebody said it is what a line of the bank says */
    case Matched = 'matched';

    /** It is what a line of the bank says, with nothing else it could be */
    case MatchedAlone = 'matched_alone';

    /** It is not, or not any more */
    case Unmatched = 'unmatched';

    /** Its source annulled it */
    case Annulled = 'annulled';

    /** Taken out to wait: its day moved out of the years open, or its year was deleted */
    case TakenOut = 'taken_out';

    /** Its source has it no more, and never said it was annulled */
    case SourceLost = 'source_lost';

    /** Somebody looked at one its source lost: the money was received */
    case Kept = 'kept';

    /** Somebody looked at one its source lost: there was no such payment */
    case AnnulledByHand = 'annulled_by_hand';

    /** Somebody deleted the vouchers that waited with the payment it said */
    case VouchersDeleted = 'vouchers_deleted';
}
