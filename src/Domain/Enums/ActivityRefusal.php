<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to an activity is refused
 */
enum ActivityRefusal: string
{
    /** Another activity has this name, whatever its capitals */
    case NameTaken = 'name_taken';

    /** Archived, it stays as it is until it is recovered */
    case Archived = 'archived';

    /** The ledger has entries of it: it is archived instead */
    case HasEntries = 'has_entries';

    /** It has a budget, or a draft of one: it is archived instead */
    case HasBudget = 'has_budget';

    /** It has a grant, whatever became of it: it is archived instead */
    case HasGrants = 'has_grants';
    /** Something is still expected of a grant of it: archived, what is left could not be entered */
    case HasOpenGrants = 'has_open_grants';
    /** Something pending was for it: it is archived instead */
    case HasPendings = 'has_pendings';
    /** The record chosen is not there, or whoever links it may not see it */
    case LinkUnavailable = 'link_unavailable';

    /** Somebody changed it since it was read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';
}
