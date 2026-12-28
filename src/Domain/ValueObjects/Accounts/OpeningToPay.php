<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the opening had to be paid because some money of a grant was left. While it is pending the
 * accounts say it there, so the grant does not owe it again.
 */
final readonly class OpeningToPay
{
    public Money $left;

    public Money $leftInAll;

    public Money $repaidInYear;

    /**
     * @param  Money|null  $left  what of it is still pending when the year ends
     * @param  Money|null  $leftInAll  until now, later years included
     * @param  Money|null  $repaidInYear  what giving money back settled of it in the year; below zero when more was undone
     */
    public function __construct(?Money $left = null, ?Money $leftInAll = null, ?Money $repaidInYear = null)
    {
        $this->left = $left ?? Money::zero();
        $this->leftInAll = $leftInAll ?? $this->left;
        $this->repaidInYear = $repaidInYear ?? Money::zero();
    }
}
