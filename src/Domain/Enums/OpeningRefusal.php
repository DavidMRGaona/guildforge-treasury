<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why the opening of the first fiscal year is refused
 */
enum OpeningRefusal: string
{
    /** There is no treasury account yet */
    case NoAccounts = 'no_accounts';

    /** Every active account says what it held, even when it was nothing */
    case BalanceMissing = 'balance_missing';

    /** An account named twice, or that does not exist */
    case AccountUnknown = 'account_unknown';

    /** A cash box holds nothing or more */
    case CashOverdrawn = 'cash_overdrawn';

    /** Two loans, deposits or funds with the same name, or one named as another category */
    case NameTaken = 'name_taken';

    /** There is already one of that kind and name in the catalogue, switched off */
    case CategoryInactive = 'category_inactive';

    /** A loan, a deposit or a fund with entries in the ledger stays what it is */
    case KindFixed = 'kind_fixed';

    /** Something pending that was settled, or given up, stays there, the way round it is and for as much at least */
    case PendingInUse = 'pending_in_use';

    /** A grant says it is money of it: it stays there, the way round it is */
    case PendingOfGrant = 'pending_of_grant';

    /** What is to be paid because money of a grant was left is more than what was left of it */
    case PendingOverLeft = 'pending_over_left';

    /** Somebody changed it since it was read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';
}
