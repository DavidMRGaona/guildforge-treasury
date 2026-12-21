<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * When something was left pending. A closing leaves its own as well, once years are closed with
 * their adjustments.
 */
enum PendingOrigin: string
{
    /** Before the first fiscal year started */
    case Opening = 'opening';
}
