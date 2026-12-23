<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum BudgetStatus: string
{
    /** Being prepared: it changes, and nothing is compared with it */
    case Draft = 'draft';

    /** That of a fiscal year, approved by the general assembly: it never changes again */
    case Approved = 'approved';

    /** That of an activity, fixed by the board: it never changes again */
    case Fixed = 'fixed';
}
