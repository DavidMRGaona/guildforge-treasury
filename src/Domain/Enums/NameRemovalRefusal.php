<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

enum NameRemovalRefusal: string
{
    /** Some text chosen is not there any more, or says something else */
    case ChangedMeanwhile = 'changed_meanwhile';

    /** Some text chosen is only changed where it is written */
    case ByHand = 'by_hand';

    /** Not even the shortest mark fits in some text chosen where the name was */
    case DoesNotFit = 'does_not_fit';
}
