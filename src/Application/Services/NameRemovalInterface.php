<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Application\DTOs\NameRemovalDTO;
use Modules\Treasury\Domain\Exceptions\NameRemovalRefusedException;
use Modules\Treasury\Domain\ValueObjects\SearchedName;

/**
 * Takes a name out of the texts of the treasury, for whoever answers somebody about their personal
 * data: also out of what a general assembly approved, whose figures never change. There is no way
 * back, and whoever calls it has asked for confirmation and checked the permission.
 */
interface NameRemovalInterface
{
    /**
     * All that was chosen or nothing. The history of each thing that has one tells that a name was
     * taken out, and neither it nor the log tells which.
     *
     * @param  list<string>  $chosen  NameMatchDTO::key() of each text as it was shown
     *
     * @throws NameRemovalRefusedException when any is not there, says something else, is changed by hand or has no room
     */
    public function remove(SearchedName $name, array $chosen, ?string $actorId): NameRemovalDTO;
}
