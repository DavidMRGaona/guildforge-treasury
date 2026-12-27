<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the opening had to be paid because some money of a grant was left, once giving it back settles it.
 * What is still pending of it the accounts say there, so the grant does not owe it again.
 */
final readonly class OpeningGivenBack
{
    public Money $again;

    public Money $againInAll;

    public Money $settledInYear;

    /**
     * @param  Money|null  $again  what of it is still pending when the year ends
     * @param  Money|null  $againInAll  until now, later years included
     * @param  Money|null  $settledInYear  what giving money back settled of it in the year; below zero when more was undone
     */
    public function __construct(?Money $again = null, ?Money $againInAll = null, ?Money $settledInYear = null)
    {
        $this->again = $again ?? Money::zero();
        $this->againInAll = $againInAll ?? $this->again;
        $this->settledInYear = $settledInYear ?? Money::zero();
    }

    /**
     * What is still pending of each grant that gives back what was left of it: what that was less what its
     * entries settle now, however they came to it. In cents, by grant.
     *
     * @param  array<string, int>  $left  what was left of each when the first year opened, less what its entries settle now
     * @param  array<string, int>  $pending  what is still pending, by what it is
     * @param  array<string, list<string>>  $chosen  the grants whose money given back settles each of them
     * @return array<string, int>
     */
    public static function stillPendingOf(array $left, array $pending, array $chosen): array
    {
        $still = [];

        foreach ($chosen as $id => $grants) {
            $of = [];

            foreach ($grants as $grant) {
                $of[$grant] = max(0, min($left[$grant] ?? 0, $pending[$id] ?? 0));
            }

            // There is less than they say between them, and nobody says whose it was: of nobody
            $gone = max(0, array_sum($of) - ($pending[$id] ?? 0));

            foreach ($of as $grant => $cents) {
                $still[$grant] = ($still[$grant] ?? 0) + max(0, $cents - $gone);
            }
        }

        foreach ($still as $grant => $cents) {
            $still[$grant] = min($cents, max(0, $left[$grant] ?? 0));
        }

        return $still;
    }
}
