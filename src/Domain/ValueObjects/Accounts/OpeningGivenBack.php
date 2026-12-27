<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What the opening had to be paid because some money of a grant was left, once entries of the grant
 * settle it. Undone, it is pending again: while it is, the accounts say it there, so the grant does not
 * owe it again.
 */
final readonly class OpeningGivenBack
{
    public Money $again;

    public Money $againInAll;

    public Money $settledInYear;

    /**
     * @param  Money|null  $again  what of it is pending again when the year ends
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
     * What is pending again of each grant, of one thing pending. It may have money of several, or a debt
     * of something else, and nobody says how much of each: only what the entries of a grant had settled
     * once, and do not any more, is known to be of it. In cents, by grant.
     *
     * @param  int  $left  what is still pending
     * @param  array<string, list<int>>  $settled  what the entries of each grant settled in all after each of them, in the order they were entered
     * @return array<string, int>
     */
    public static function pendingAgain(int $left, array $settled): array
    {
        $again = array_map(static fn (array $after): int => max(0, ...$after) - end($after), array_filter($settled));
        // Another entry has settled some of it since, and it does not say whose it was: of nobody
        $gone = max(0, array_sum($again) - $left);

        return array_map(static fn (int $cents): int => max(0, $cents - $gone), $again);
    }
}
