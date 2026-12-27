<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum VoucherArchiveStatus: string
{
    case Pending = 'pending';

    case Ready = 'ready';

    case Failed = 'failed';
}
