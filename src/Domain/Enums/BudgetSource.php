<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a draft starts from
 */
enum BudgetSource: string
{
    /** The last version decided of the same budget, whole */
    case Current = 'current';

    /** The last one approved of the fiscal year before, without the categories switched off since */
    case PreviousYear = 'previous_year';

    case Blank = 'blank';
}
