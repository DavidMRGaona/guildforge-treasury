<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Where a payment of another module is, for the ledger
 */
enum PaymentState: string
{
    /** Named, and nothing read of it yet: it only lasts while it is being dealt with */
    case Unread = 'unread';

    /** An entry in force says it */
    case Entered = 'entered';

    /** Something keeps it, or what changed of it, out of the ledger for now */
    case Waiting = 'waiting';

    /** It is before the first fiscal year, so it is in the opening balances */
    case BeforeStart = 'before_start';

    /** Its source annulled it, or somebody did after its source lost it */
    case Annulled = 'annulled';
}
