<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to a budget is refused
 */
enum BudgetRefusal: string
{
    /** One draft at a time */
    case DraftExists = 'draft_exists';

    /** There is no draft any more: somebody deleted it, or it was approved or fixed */
    case NoDraft = 'no_draft';

    /** What it was to start from is not there */
    case NothingToCopy = 'nothing_to_copy';

    /** The fiscal year is closed: what it is compared with is part of what waits for approval */
    case YearClosed = 'year_closed';

    /** The fiscal year is approved, its budget with it */
    case YearApproved = 'year_approved';

    /** The activity is archived */
    case ActivityArchived = 'activity_archived';

    /** A category does not exist, was switched off since or is neither of income nor of expense */
    case CategoryUnavailable = 'category_unavailable';

    /** A budget that says nothing is neither approved nor fixed */
    case IsEmpty = 'empty';

    /** The general assembly has not been held yet */
    case AssemblyInFuture = 'assembly_in_future';

    /** The version before was approved later than that */
    case AssemblyBeforePrevious = 'assembly_before_previous';

    /** Somebody changed it since it was read: going on would undo what they did, or approve it unseen */
    case ChangedMeanwhile = 'changed_meanwhile';
}
