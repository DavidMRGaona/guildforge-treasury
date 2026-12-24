<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to something pending is refused
 */
enum PendingRefusal: string
{
    /** Its fiscal year is closed or approved */
    case YearNotOpen = 'year_not_open';

    /** It is part of what the first year opened with, and is corrected there */
    case OfOpening = 'of_opening';

    /** The category does not exist, is switched off or is not for that */
    case CategoryUnavailable = 'category_unavailable';

    /** What is still to come of a grant is worked out from what is shared to it */
    case GrantsCategory = 'grants_category';

    /** Nor what has to be given back of one: what is left of it is owed already */
    case RepaidGrantsCategory = 'repaid_grants_category';

    /** The activity does not exist or is archived */
    case ActivityUnavailable = 'activity_unavailable';

    /** The grant does not exist, or its status takes no expenses */
    case GrantUnavailable = 'grant_unavailable';

    /** Entries settle it, or part of it was given up: it is neither deleted nor turned the other way round */
    case InUse = 'in_use';

    /** Less than what has been settled and given up of it already */
    case SettledMore = 'settled_more';

    /** Nothing is left of it to give up */
    case NothingLeft = 'nothing_left';

    /** It is given up in an open year after its own */
    case WriteOffYear = 'write_off_year';

    /** Somebody changed it since it was read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';
}
