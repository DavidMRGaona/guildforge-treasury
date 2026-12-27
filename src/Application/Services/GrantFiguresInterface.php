<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Application\DTOs\GrantFiguresDTO;

/**
 * What the ledger says of the grants, always worked out from it: what is shared to them and what
 * settles something the opening had to be collected of them. With what there was before the first
 * fiscal year, that each grant says and the ledger does not.
 */
interface GrantFiguresInterface
{
    /**
     * Until now; all zeros when nothing is shared to it, or it is not there
     */
    public function of(string $grantId): GrantFiguresDTO;

    /**
     * The same of several at once
     *
     * @param  list<string>  $grantIds
     * @return array<string, GrantFiguresDTO> by grant, all of them
     */
    public function ofEach(array $grantIds): array;

    /**
     * What there has been in one fiscal year, for the grants with anything in it; what was before the
     * first one is of none
     *
     * @return array<string, GrantFiguresDTO> by grant
     */
    public function ofYear(string $fiscalYearId): array;

    /**
     * What there has been until the end of a fiscal year, for the grants with anything by then: what
     * is left over, or was spent before it came in, goes to its balance sheet
     *
     * @return array<string, GrantFiguresDTO> by grant
     */
    public function untilYear(string $fiscalYearId): array;
}
