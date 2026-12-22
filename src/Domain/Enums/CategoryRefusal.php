<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a change to a category is refused
 */
enum CategoryRefusal: string
{
    /** Another category has this name, whatever its capitals */
    case NameTaken = 'name_taken';

    /** The treasury files money in it: it is only renamed */
    case Reserved = 'reserved';

    /** The first fiscal year opened with it: its type is changed in the opening, and it is not deleted */
    case InOpening = 'in_opening';

    /** Somebody changed it since it was read: saving would undo what they did */
    case ChangedMeanwhile = 'changed_meanwhile';
}
