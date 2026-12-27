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

    public function isGivenBack(int $euros): void
    {
        $this->kept -= $euros;
        $this->takeFromTheOpening($euros);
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

    private function takeFromTheOpening(int $euros): void
    {
        $this->leftOfTheOpening -= min($this->leftOfTheOpening, $euros);
    }
}
