<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why the treasury settings are refused
 */
enum SettingsRefusal: string
{
    /** The month fiscal years start in is fixed once there is one */
    case StartMonthFixed = 'start_month_fixed';

    /** «Pendiente de clasificar» is an account of its own */
    case UnclassifiedAccountShared = 'unclassified_account_shared';

    /** An account chosen does not exist or is not active any more */
    case AccountUnavailable = 'account_unavailable';

    /** Somebody changed them since they were read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';
}
