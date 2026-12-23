<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a pass over a source of payments is doing, in this order
 */
enum PassPhase: string
{
    /** What waits, or was announced and not dealt with */
    case Pending = 'pending';

    /** Everything the source holds since the first fiscal year */
    case History = 'history';

    /** What the ledger follows and the source did not return */
    case Unseen = 'unseen';
}
