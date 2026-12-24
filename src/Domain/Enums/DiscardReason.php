<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a line of a bank statement needs nothing in the ledger
 */
enum DiscardReason: string
{
    /** It came in another statement */
    case Repeated = 'repeated';

    /** The ledger has it in some way no entry shows */
    case InLedger = 'in_ledger';

    /** The bank entered it by mistake and took it back */
    case Cancelled = 'cancelled';

    /** Said in its note */
    case Other = 'other';
}
