<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a movement of a file is beside those already imported
 */
enum StatementStanding: string
{
    case New = 'new';

    /** Imported already: another file has it, or this one before */
    case Known = 'known';

    /** It may be one imported already: same day and amount, and another text or balance */
    case Doubtful = 'doubtful';
}
