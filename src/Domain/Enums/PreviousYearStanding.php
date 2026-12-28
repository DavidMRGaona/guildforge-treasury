<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Whether the accounts of a year may be told next to those of the one before, and why not
 */
enum PreviousYearStanding: string
{
    case Approved = 'approved';

    /** Compared too, saying so: it may still be reopened */
    case Waiting = 'waiting';

    case Open = 'open';

    /** The ledger is another since it was closed */
    case Outdated = 'outdated';

    case Unreadable = 'unreadable';
}
