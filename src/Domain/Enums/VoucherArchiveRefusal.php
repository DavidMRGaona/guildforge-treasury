<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why no ZIP of the vouchers of a grant is prepared
 */
enum VoucherArchiveRefusal: string
{
    case Impersonating = 'impersonating';

    /** None of its expenses has a file */
    case Nothing = 'nothing';

    case TooBig = 'too_big';

    case NotQueued = 'not_queued';
}
