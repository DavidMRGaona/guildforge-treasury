<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to a treasury account is refused
 */
enum AccountRefusal: string
{
    /** Another account has this name, whatever its capitals */
    case NameTaken = 'name_taken';

    /** The first fiscal year opened with money in it */
    case HasOpeningBalance = 'has_opening_balance';

    /** The ledger has entries in it */
    case HasEntries = 'has_entries';

    /** Its balance has been checked */
    case HasBalanceChecks = 'has_balance_checks';

    /** Some statement of the bank has been imported in it */
    case HasStatements = 'has_statements';

    /** The settings send payments to it: they are changed first */
    case InSettings = 'in_settings';

    /** The first fiscal year opened with it overdrawn, which a cash box never is */
    case OpeningOverdrawn = 'opening_overdrawn';

    /** Somebody changed it since it was read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';
}
