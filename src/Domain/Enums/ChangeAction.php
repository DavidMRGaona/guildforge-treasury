<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum ChangeAction: string
{
    case Created = 'created';

    case Updated = 'updated';

    case Deleted = 'deleted';

    /** Only its vouchers, which change in any fiscal year */
    case VouchersUpdated = 'vouchers_updated';

    case Archived = 'archived';

    case Recovered = 'recovered';

    case Approved = 'approved';

    case Fixed = 'fixed';
}
