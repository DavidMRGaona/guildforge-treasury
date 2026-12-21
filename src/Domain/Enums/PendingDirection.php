<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum PendingDirection: string
{
    /** Yet to be collected */
    case Receivable = 'receivable';

    /** Yet to be paid */
    case Payable = 'payable';
}
