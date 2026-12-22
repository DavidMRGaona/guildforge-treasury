<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a recorded change is of
 */
enum ChangeSubject: string
{
    /** What the first fiscal year opened with; its id is the year's */
    case Opening = 'opening';
}
