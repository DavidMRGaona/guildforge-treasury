<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\MoneyLeftOver;

/**
 * What is left over of a grant in the accounts of a year. It is only there while they are worked out:
 * the copy of a closed year does not keep it.
 */
final readonly class GrantRemainder
{
    /**
     * @param  Money  $letGo  of one closed, what is not owed any more and counts as income, until then
     * @param  Money  $letGoInYear  what of it was not so when the year started; below zero when there is less
     * @param  Money  $ofTheOpening  what the opening had and was neither spent nor given back
     * @param  Money  $toCome  what the opening had to be collected and is still pending
     */
    public function __construct(
        public Money $letGo,
        public Money $letGoInYear,
        public Money $ofTheOpening,
        public Money $toCome,
    ) {}

    public function left(): MoneyLeftOver
    {
        return MoneyLeftOver::of($this->letGo, $this->ofTheOpening, $this->toCome);
    }
}
