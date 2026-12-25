<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What becomes of a text when a name is taken out of it
 */
enum NameTreatment
{
    /** It says something else where the name was */
    case Replaced;

    /** It is one datum of somebody, which means nothing with a part changed */
    case Emptied;

    /** Changing a part would break it, so somebody changes it where it is written */
    case ByHand;
}
