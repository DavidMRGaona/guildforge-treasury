<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

/**
 * What the opening had to be paid because it was left of some grants, and a bill, followed by hand euro by
 * euro. It only knows where the money is: what came in of each grant, what was spent on it or given back,
 * and what nobody waits for any more. What each entry settles is not worked out here: the ledger says it,
 * and what is owed in all has to be the same. In cents, until the end of a year.
 *
 * @phpstan-type Shares array<string, array{kind: string, amount: int}>
 * @phpstan-type Movement array{year: int, isIncome: bool, amount: int, shares: Shares, settles: string|null, isWhole: bool, settled: int, undone: array<string, array{year: int, amount: int, shares: array<string, int>, settled: int}>}
 */
final class OpeningOnPaper
{
    /** @var array<string, array{before: int, spent: int, granted: int, isClosed: bool}> */
    public array $grants = [];

    /** @var array<string, Movement> what it settles is one of the grants, the bill or nothing */
    public array $movements = [];

    /** @var array<string, array<int, int>> what nobody waits for any more of what was left of each, by year */
    public array $givenUp = [];

    public function __construct(public readonly int $bill, public readonly int $cash) {}

    public function opens(string $grant, int $before, int $spent, int $granted): void
    {
        $this->grants[$grant] = ['before' => $before, 'spent' => $spent, 'granted' => $granted, 'isClosed' => false];
    }

    /**
     * What is owed to everybody. One of the grants below zero has something still to come, which takes nothing
     * from what is owed of the others
     */
    public function owed(int $year): int
    {
        return $this->bill - $this->settledOf('bill', $year) + array_sum(array_map(fn (string $grant): int => max(0, $this->owedOf($grant, $year)), array_keys($this->grants)));
    }

    /**
     * The same less what is still to come
     */
    public function owedInAll(int $year): int
    {
        return $this->bill - $this->settledOf('bill', $year) + array_sum(array_map(fn (string $grant): int => $this->owedOf($grant, $year), array_keys($this->grants)));
    }

    /**
     * What was kept over what may be, without what is there still and nobody waits for. Below zero, what is still
     * to come, never more than what is left of what was granted. Once closed nobody waits for anything, but for
     * what the opening said.
     */
    private function owedOf(string $grant, int $year): int
    {
        ['before' => $came, 'spent' => $spent, 'granted' => $granted, 'isClosed' => $isClosed] = $this->grants[$grant];
        $left = $came - $spent;
        $repaid = $this->movedOf($grant, 'repaid', $year);
        $came += $this->movedOf($grant, 'received', $year);
        $spent += $this->movedOf($grant, 'spent', $year);

        if ($isClosed) {
            return max(0, $left - $this->settledOf($grant, $year) - $this->givenUpOf($grant, $year));
        }

        $owed = $came - $repaid - min($spent, $granted);

        if ($owed < 0) {
            return max($owed, min(0, $came - $granted));
        }

        // What was left goes out first, and with it what nobody waited for
        $stillThere = max(0, $left - $this->movedOf($grant, 'repaid', $year) - $this->movedOf($grant, 'spent', $year));

        return $owed - min($owed, $stillThere, $this->givenUpOf($grant, $year) + $this->settledForNothingOf($grant, $year));
    }

    /**
     * Whether the ledger knows of all the money of the grants that went out that it was what was left. While
     * something is pending, what went out without saying so is told as if it were still there
     */
    public function isKnown(int $year): bool
    {
        return array_all(array_keys($this->grants), function (string $grant) use ($year): bool {
            $isPending = $this->grants[$grant]['before'] - $this->grants[$grant]['spent'] - $this->settledOf($grant, $year) - $this->givenUpOf($grant, $year) > 0;
            $wentOut = $this->movedOf($grant, 'repaid', $year) + $this->movedOf($grant, 'spent', $year);

            return ! $isPending || $wentOut <= $this->settledOf($grant, $year) - $this->settledForNothingOf($grant, $year);
        });
    }

    /**
     * What there is in the bank
     */
    public function cash(int $year): int
    {
        $cash = $this->cash;

        foreach ($this->movements as $movement) {
            $cash += $this->left($movement, $year) * ($movement['isIncome'] ? 1 : -1);
        }

        return $cash;
    }

    /**
     * What is left of an entry once what was undone of it is taken away
     *
     * @param  Movement  $movement
     */
    public function left(array $movement, int $year): int
    {
        return $movement['year'] > $year ? 0 : $movement['amount'] - array_sum(array_column($this->undoneUntil($movement, $year), 'amount'));
    }

    /**
     * The same of what is of a grant
     *
     * @param  Movement  $movement
     */
    public function shareLeft(array $movement, string $grant, int $year): int
    {
        return $movement['year'] > $year ? 0 : ($movement['shares'][$grant]['amount'] ?? 0) - array_sum(array_map(static fn (array $undone): int => $undone['shares'][$grant] ?? 0, $this->undoneUntil($movement, $year)));
    }

    public function movedOf(string $grant, string $kind, int $year): int
    {
        return array_sum(array_map(fn (array $movement): int => ($movement['shares'][$grant]['kind'] ?? null) === $kind ? $this->shareLeft($movement, $grant, $year) : 0, $this->movements));
    }

    /**
     * @param  Movement  $movement
     */
    public function settledLeft(array $movement, int $year): int
    {
        return $movement['year'] > $year ? 0 : $movement['settled'] - array_sum(array_column($this->undoneUntil($movement, $year), 'settled'));
    }

    private function settledOf(string $what, int $year): int
    {
        return array_sum(array_map(fn (array $movement): int => $movement['settles'] === $what ? $this->settledLeft($movement, $year) : 0, $this->movements));
    }

    /**
     * What somebody said that was settled with an entry and nobody paid: that nothing else was to be left
     */
    private function settledForNothingOf(string $grant, int $year): int
    {
        return array_sum(array_map(fn (array $movement): int => $movement['isWhole'] && $movement['settles'] === $grant ? max(0, $this->settledLeft($movement, $year) - $this->shareLeft($movement, $grant, $year)) : 0, $this->movements));
    }

    private function givenUpOf(string $grant, int $year): int
    {
        return array_sum(array_filter($this->givenUp[$grant] ?? [], static fn (int $of): bool => $of <= $year, ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param  Movement  $movement
     * @return array<string, array{year: int, amount: int, shares: array<string, int>, settled: int}>
     */
    private function undoneUntil(array $movement, int $year): array
    {
        return array_filter($movement['undone'], static fn (array $undone): bool => $undone['year'] <= $year);
    }
}
