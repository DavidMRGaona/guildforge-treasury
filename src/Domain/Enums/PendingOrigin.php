<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * When something was left pending
 */
enum PendingOrigin: string
{
    /** Before the first fiscal year started: it is part of what that year opened with */
    case Opening = 'opening';

    /** When its fiscal year ended: it counts in the result of that year */
    case Closing = 'closing';
}
