<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What a reversal of an entry may be: up to what is left of it, on a day of the oldest open year
 */
final readonly class ReversalOptionsDTO
{
    /**
     * @param  GrantShareList  $grants  what is left of it for each grant
     */
    public function __construct(
        public Money $left,
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
        public GrantShareList $grants = new GrantShareList,
    ) {}

    /**
     * How a part of it undoes what is shared to each grant: in proportion, in whole cents, and at
     * least what makes the shares still fit in what is left of the entry
     */
    public function proposal(Money $undone): GrantShareList
    {
        $part = min($undone->cents, $this->left->cents);
        $cents = array_map(fn (GrantShare $share): int => intdiv($share->amount->cents * $part, $this->left->cents), $this->grants->byGrant());
        $missing = $this->grants->total()->cents - array_sum($cents) - ($this->left->cents - $part);

        $shares = [];
        foreach ($this->grants->shares as $share) {
            // Fewer than one cent each is missing, so whoever has room for one takes it
            $takes = $missing > 0 && $cents[$share->grantId] < $share->amount->cents ? 1 : 0;
            $missing -= $takes;
            $amount = Money::fromCents($cents[$share->grantId] + $takes);
            if ($amount->isPositive()) {
                $shares[] = new GrantShare($share->grantId, $share->kind, $amount);
            }
        }

        return new GrantShareList($shares);
    }
}
