<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the opening had to be paid because some money of a grant was left, once giving it back settles
 * it. While it is pending the accounts say it there, so the grant does not owe it again.
 */
final readonly class OpeningGivenBack
{
    public Money $left;

    public Money $leftInAll;

    public Money $settledInYear;

    /**
     * @param  Money|null  $left  what of it is still pending when the year ends
     * @param  Money|null  $leftInAll  until now, later years included
     * @param  Money|null  $settledInYear  what giving money back settled of it in the year; below zero when more was undone
     */
    public function __construct(?Money $left = null, ?Money $leftInAll = null, ?Money $settledInYear = null)
    {
        $this->left = $left ?? Money::zero();
        $this->leftInAll = $leftInAll ?? $this->left;
        $this->settledInYear = $settledInYear ?? Money::zero();
    }
}
