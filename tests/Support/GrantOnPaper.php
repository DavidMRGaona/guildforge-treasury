<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

/**
 * A grant followed by hand, one movement after another, to compare what the accounts say with. It
 * shares nothing with them: it only knows where the money is. In euros.
 *
 * Of what the first year opened with, what nobody had spent is kept apart: it is what is spent first
 * and what is given back first. Whoever said in the opening that it was to be paid has it there; the
 * grant only tells what is owed besides.
 */
final class GrantOnPaper
{
    /** What came in, before and since */
    public int $came;

    /** What came in and was not given back */
    public int $kept;

    /** What is left of what the opening had and nobody had spent */
    public int $leftOfTheOpening;

    public function __construct(public int $before, public int $spent, public int $granted = 1_000)
    {
        $this->came = $before;
        $this->kept = $before;
        $this->leftOfTheOpening = max(0, $before - $spent);
    }

    public function comesIn(int $euros): void
    {
        $this->came += $euros;
        $this->kept += $euros;
    }

    public function isSpent(int $euros): void
    {
        $this->spent += $euros;
        $this->takeFromTheOpening($euros);
    }

    /**
     * What had been left over goes first. It was the association's until now, so it costs. Then what the
     * year started owing, which costs nothing. And then what had been earned before, if it had.
     *
     * @param  int  $owed  what was told as owed when the year started
     * @return int what of it may be a cost, when it had been earned another year
     */
    public function isGivenBack(int $euros, int $owed): int
    {
        $this->kept -= $euros;
        $leftOver = $this->takeFromTheOpening($euros);
        $debt = min($euros - $leftOver, max(0, $owed));

        return $euros - $debt;
    }

    /**
     * What was given back is here again, and it is owed as it was
     */
    public function isUndone(int $euros): void
    {
        $this->kept += $euros;
    }

    /**
     * All that would have to be given back if somebody asked for it now, the opening's included. Below
     * zero, what is still to come: never more than what is left of what was granted.
     *
     * @param  int|null  $final  what was kept in the end, of one closed: that is what it was
     */
    public function owed(?int $final): int
    {
        $isRight = min($this->spent, $final ?? $this->granted);
        $owed = $this->kept - $isRight;

        return $owed >= 0 || $final !== null ? $owed : max($owed, min(0, $this->came - $this->granted));
    }

    /**
     * What is left in the end of what came in since the opening, neither spent nor given back: once the
     * grant is closed nobody waits for it, and it is the association's. Asked once all has happened.
     */
    public function leftSinceTheOpening(): int
    {
        return max(0, $this->kept - $this->spent) - $this->leftOfTheOpening;
    }

    /**
     * What is owed of one closed: what was kept in the end is right, and of what is there now, what will
     * stay is owed to nobody from the day it is there. The opening's is as it was.
     *
     * @param  int  $final  what was kept in the end
     * @param  int  $stays  leftSinceTheOpening(), in the end
     */
    public function owedOnceClosed(int $final, int $stays): int
    {
        $owed = $this->owed($final);

        return $owed <= $this->leftOfTheOpening ? $owed : max($this->leftOfTheOpening, $owed - $stays);
    }

    private function takeFromTheOpening(int $euros): int
    {
        $taken = min($this->leftOfTheOpening, $euros);
        $this->leftOfTheOpening -= $taken;

        return $taken;
    }
}
