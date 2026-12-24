<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to a grant is refused
 */
enum GrantRefusal: string
{
    /** The activity does not exist, or it is archived and takes nothing new */
    case ActivityUnavailable = 'activity_unavailable';
    /** Its activity is archived: it is recovered before the grant goes on */
    case ActivityArchived = 'activity_archived';
    /** Money of an approved fiscal year is shared to it: it stays of its activity */
    case ActivityFixed = 'activity_fixed';
    /** Money of the ledger is shared to it: it is neither deleted nor said not to be granted */
    case HasShares = 'has_shares';
    /** It pays for something pending: it is neither deleted nor said not to be granted */
    case HasPendings = 'has_pendings';
    /** Somebody changed it since it was read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';
}
