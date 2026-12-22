<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum FiscalYearStatus: string
{
    /** Takes entries */
    case Open = 'open';

    /** Closed, waiting for the general assembly; may still be reopened */
    case Closed = 'closed';

    /** Approved by the general assembly: its figures never change again */
    case Approved = 'approved';
}
