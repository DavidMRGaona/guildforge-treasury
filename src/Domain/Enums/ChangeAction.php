<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum ChangeAction: string
{
    case Created = 'created';

    case Updated = 'updated';

    case Deleted = 'deleted';
}
