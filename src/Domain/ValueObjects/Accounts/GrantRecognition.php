<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects\Accounts;

use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What a grant counts as in the accounts of a year (accounting plan for small non-profit entities,
 * rule 20): it is earned as what it pays for is spent. What came in and is not earned is owed, and
 * what is earned and has not come in is to be collected, up to what was granted by the end of the
 * year. Once closed nobody waits for what was neither spent nor given back: it is income of the first
 * year not closed yet that has it. Amounts are those until that day unless they say otherwise.
 */
final readonly class GrantRecognition
{
    /**
     * @param  bool  $isGrantedByThen  whether it was decided by the last day of the year
     * @param  bool  $isClosed  nothing else is expected of it: it is what came in, whenever that was
     * @param  Money  $spent  what is still to be paid and is of it included
     * @param  Money  $received  all that came in, over what was granted too, with $already whole
     * @param  Money  $receivedInAll  until now, later years included, and without what was lost: what really came in
     * @param  Money  $repaidInAll  until now, later years included
     * @param  Money  $spentInAll  as $spent, until now, later years included
     * @param  Money  $earnedBefore  what it had been income of when the year started; what the opening counted, for the first one
     * @param  Money  $already  what of $received the opening of the first year counted: in its accounts or still to be collected, so it is in
     *                          the social fund and never income again
     * @param  Money  $lost  what of $already never came in: given up, or settled for less. The ledger and what was given up say its cost
     * @param  Money  $lostInAll  until now, later years included
     * @param  OpeningGivenBack  $givenBack  what the opening had to be paid of it, once giving it back settles it
     */
    public function __construct(
        private Money $granted,
        private bool $isGrantedByThen,
        private bool $isClosed,
        private Money $received,
        private Money $spent,
        private Money $repaid,
        private Money $receivedInYear,
        private Money $repaidInYear,
        private Money $receivedInAll,
        private Money $repaidInAll,
        private Money $spentInAll,
        private Money $earnedBefore,
        private Money $already,
        private Money $lost,
        private Money $lostInAll,
        private OpeningGivenBack $givenBack = new OpeningGivenBack,
    ) {}

    /**
     * All it has been income of, less what was given back. What was lost had been, so it stays here:
     * its cost is told apart.
     */
    public function earned(): Money
    {
        return $this->position()->plus($this->received)->minus($this->repaid);
    }

    /**
     * What it is income of in the year; below zero when less was granted after all
     */
    public function income(): Money
    {
        return $this->earned()->minus($this->earnedBefore)->plus($this->repaidCost());
    }

    /**
     * What was given back in the year and had been income of another one, or was in the opening: only
     * that is a cost. What the opening had and nobody spent is given back first, then what was owed when
     * the year started. Below zero when it was undone and is pending again as the opening had it: that
     * is no income.
     */
    public function repaidCost(): Money
    {
        if ($this->repaidInYear->isNegative() && $this->givenBack->settledInYear->isNegative()) {
            $earned = $this->earned()->minus($this->earnedBefore)->cents;

            return Money::fromCents(-max(0, min($earned, -$this->repaidInYear->cents, -$this->givenBack->settledInYear->cents)));
        }

        $lost = $this->earnedBefore->minus($this->earned())->cents;

        $repaidBefore = $this->repaid->minus($this->repaidInYear);
        $owed = $this->received->minus($this->receivedInYear)->minus($repaidBefore)->minus($this->earnedBefore);

        $ofTheOpening = min($this->repaidInYear->cents, max($this->unspentOfTheOpening($repaidBefore)->cents, $this->givenBack->settledInYear->cents));

        return Money::fromCents(max(0, min($lost, max($ofTheOpening, $this->repaidInYear->cents - max(0, $owed->cents)))));
    }

    /**
     * Above zero, what is to be collected; below, what is owed. What the opening had and was not spent
     * is no debt of here: whoever says that it is to be paid has it there already, and to whoever does
     * not, giving it back costs then. Nor is what stays of one closed.
     */
    public function position(): Money
    {
        $left = $this->due()->minus($this->kept());

        return Money::fromCents($left->isPositive()
            ? max(0, $left->cents - $this->stillLost()->cents)
            : min(0, $left->cents + $this->leftOfTheOpening()->cents + $this->stays()->cents));
    }

    /**
     * What is not owed any more because it is closed, and is income instead: what would be owed if it
     * were open, less what is still to be spent or given back in a later year
     */
    public function letGo(): Money
    {
        if (! $this->isClosed) {
            return Money::zero();
        }

        $open = clone ($this, ['isClosed' => false]);

        return Money::fromCents(max(0, min(0, $this->position()->cents) - $open->position()->cents));
    }

    /**
     * What the opening had and has been neither spent nor given back: it is in the social fund, so it is
     * never income again. What is pending because giving it back was undone is told there too, though
     * more was given back since.
     */
    public function leftOfTheOpening(): Money
    {
        $open = $this->isClosed ? clone ($this, ['isClosed' => false]) : $this;
        $over = max(0, $this->kept()->minus($open->due())->cents);

        return Money::fromCents(max($this->unspentOfTheOpening($this->repaid)->cents, min($this->givenBack->left->cents, $over)));
    }

    /**
     * What of it may be kept: what was spent, up to what was granted. What came in over that was never
     * earned: giving it back takes nothing away.
     */
    private function due(): Money
    {
        $most = match (true) {
            $this->isClosed => $this->receivedInAll->minus($this->repaidInAll),
            $this->isGrantedByThen => $this->upToGranted(Money::fromCents(max($this->granted->cents, $this->came()->cents))),
            // Nobody owes it yet; what came in was granted, whatever its day says
            default => $this->upToGranted($this->came()),
        };

        return Money::fromCents(max(0, min($this->spent->cents, $most->cents)));
    }

    /**
     * What came in since the opening and, in the end, was neither spent nor given back of one closed.
     * What is still to be spent or given back in a later year is not of it: the year still owes that.
     */
    private function stays(): Money
    {
        if (! $this->isClosed) {
            return Money::zero();
        }

        $left = max(0, $this->receivedInAll->minus($this->repaidInAll)->minus($this->spentInAll)->cents);
        $ofTheOpening = max(0, $this->already->minus($this->lostInAll)->minus($this->spentInAll)->minus($this->repaidInAll)->cents, $this->givenBack->leftInAll->cents);

        return Money::fromCents(max(0, $left - $ofTheOpening));
    }

    /**
     * What is left of what the opening had and nobody spent, which is what is given back first
     *
     * @param  Money  $repaid  until when it is asked
     */
    private function unspentOfTheOpening(Money $repaid): Money
    {
        return Money::fromCents(max(0, $this->already->minus($this->lost)->minus($this->spent)->minus($repaid)->cents));
    }

    /**
     * What came in, or is still pending as the opening left it
     */
    private function came(): Money
    {
        return $this->received->minus($this->lost);
    }

    private function kept(): Money
    {
        return $this->came()->minus($this->repaid);
    }

    /**
     * What was lost is never to be collected again because something else is spent. Only what is still
     * to come of what was granted may be it: once more than the rest comes in, it was not lost after all.
     */
    private function stillLost(): Money
    {
        return $this->isClosed ? Money::zero() : Money::fromCents(min($this->lost->cents, max(0, $this->granted->minus($this->came())->cents)));
    }

    private function upToGranted(Money $amount): Money
    {
        return Money::fromCents(min($this->granted->cents, $amount->minus($this->repaid)->cents));
    }
}
