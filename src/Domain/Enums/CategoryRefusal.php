<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to a category is refused
 */
enum CategoryRefusal: string
{
    /** Another category has this name, whatever its capitals */
    case NameTaken = 'name_taken';

    /** The treasury files money in it: it is only renamed */
    case Reserved = 'reserved';

    /** The first fiscal year opened with it: its type is changed in the opening, and it is not deleted */
    case InOpening = 'in_opening';

    /** The ledger has entries in it: it is not deleted, and its type is fixed */
    case HasEntries = 'has_entries';

    /** Some budget expects something of it, drafts included: it is not deleted, and its type is fixed */
    case InBudget = 'in_budget';

    /** Something pending counts in it, or something given up: it is not deleted, and its type is fixed */
    case HasPendings = 'has_pendings';

    /** Somebody changed it since it was read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';
}
