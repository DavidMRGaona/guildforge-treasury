<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Domain\ValueObjects\SearchedName;

/**
 * Looks for a name in every text the treasury keeps, the history and the copies of the closed years
 * included. It reads them all, so it is asked for one person at a time and never while a page loads.
 * It does not look inside the files of the vouchers.
 */
interface NameSearchInterface
{
    /**
     * The texts that say any of them, each once, in the order of TextPlace
     *
     * @param  list<SearchedName>  $names
     * @return list<NameMatchDTO>
     *
     * @phpstan-impure
     */
    public function find(array $names): array;
}
