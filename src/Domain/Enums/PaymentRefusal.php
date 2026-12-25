<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why something asked about the payments of other modules is refused
 */
enum PaymentRefusal: string
{
    /** Nobody offers that source now */
    case SourceUnknown = 'source_unknown';

    /** It is being followed already */
    case SourceActive = 'source_active';

    /** There is no fiscal year to enter them in */
    case NotStarted = 'not_started';

    /** The settings say no account for those that have none of their own */
    case NoUnclassifiedAccount = 'no_unclassified_account';

    /** They would go elsewhere than somebody was told: a year or the settings have changed meanwhile */
    case PreviewChanged = 'preview_changed';

    /** Its source has it again, or somebody has reviewed it meanwhile */
    case NotUnavailable = 'not_unavailable';

    /** Its source says it was paid: it is followed again */
    case StillPaid = 'still_paid';

    /** Its source cannot be asked now, so nobody knows whether it was paid */
    case SourceUnreadable = 'source_unreadable';

    /** Its year is approved and no other takes the reversal */
    case NoOpenYear = 'no_open_year';

    /** The vouchers that wait with it are not the ones somebody saw: it may be in the ledger again, with them */
    case VouchersChanged = 'vouchers_changed';
}
