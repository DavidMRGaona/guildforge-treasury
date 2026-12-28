<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

/**
 * One thing the opening had to be paid, with what was left of some grants and a bill, followed by hand
 * euro by euro: of whom each is. It shares nothing with what is compared with it. In euros.
 *
 * @phpstan-type Movement array{grant: string, kind: string, amount: int, settled: int|null, undone: array<string, array{amount: int, settled: int}>}
 */
final class OpeningOnPaper
{
    /** @var array<string, array{before: int, spent: int, granted: int, isClosed: bool}> */
    public array $grants = [];

    /** @var array<string, Movement> what is settled is null when nobody said that it settles it */
    public array $movements = [];

    public function __construct(public int $bill, public int $cash) {}

    public function opens(string $grant, int $before, int $spent, int $granted): void
    {
        $this->grants[$grant] = ['before' => $before, 'spent' => $spent, 'granted' => $granted, 'isClosed' => false];
    }

    /**
     * What is still pending of a grant: what was left of it when the first year opened, less what its
     * entries settled
     *
     * @param  string|null  $but  one that does not count
     */
    public function pendingOf(string $grant, ?string $but = null): int
    {
        $left = $this->grants[$grant]['before'] - $this->grants[$grant]['spent'];

        foreach ($this->of($grant) as $id => $movement) {
            $left -= $id === $but ? 0 : (int) $movement['settled'] - array_sum(array_column($movement['undone'], 'settled'));
        }

        return $left;
    }

    /**
     * All that is still pending, the bill's too
     */
    public function pending(): int
    {
        return $this->bill + array_sum(array_map($this->pendingOf(...), array_keys($this->grants)));
    }

    /**
     * Whether it can: with nothing of the grant left there, it settles nothing
     */
    public function move(string $id, string $grant, string $kind, int $amount, bool $settles): bool
    {
        $left = $this->pendingOf($grant, $id);

        if ($settles && $left <= 0) {
            return false;
        }

        $this->movements[$id] = ['grant' => $grant, 'kind' => $kind, 'amount' => $amount, 'settled' => $settles ? min($amount, $left) : null, 'undone' => []];

        return true;
    }

    /**
     * What went past what was left there is undone first. It cannot be when the grant would settle more than
     * was left of it then
     *
     * @param  int  $amount  what is undone in all by this one; 0 when it is not there any more
     */
    public function undo(string $id, string $undo, int $amount): bool
    {
        $before = $this->movements[$id];
        $others = $before['undone'];
        unset($others[$undo]);
        $past = $before['amount'] - (int) $before['settled'] - array_sum(array_column($others, 'amount')) + array_sum(array_column($others, 'settled'));
        $settledLeft = (int) $before['settled'] - array_sum(array_column($others, 'settled'));
        $this->movements[$id]['undone'] = $amount === 0 ? $others : [...$others, $undo => ['amount' => $amount, 'settled' => max(0, min($settledLeft, $amount - max(0, $past)))]];

        if (isset($before['undone'][$undo]) && $this->pendingOf($before['grant']) < 0) {
            $this->movements[$id] = $before;

            return false;
        }

        return true;
    }

    /**
     * What is owed of a grant whoever says it: what was kept over what may be. Below zero, what is still to come
     */
    public function owedOf(string $grant): int
    {
        ['before' => $came, 'spent' => $spent, 'granted' => $granted, 'isClosed' => $isClosed] = $this->grants[$grant];
        $repaid = 0;

        foreach ($this->of($grant) as $movement) {
            $amount = $this->amountOf($movement);
            [$came, $spent, $repaid] = [$came + ($movement['kind'] === 'received' ? $amount : 0), $spent + ($movement['kind'] === 'spent' ? $amount : 0), $repaid + ($movement['kind'] === 'repaid' ? $amount : 0)];
        }

        // Nobody waits for anything else of one closed: only what is pending is there
        if ($isClosed) {
            return max(0, $this->pendingOf($grant));
        }

        $owed = $came - $repaid - min($spent, $granted);

        return $owed >= 0 ? $owed : max($owed, min(0, $came - $granted));
    }

    /**
     * What each grant owes besides what is still pending of it, all together; below zero, to be collected
     */
    public function owedBesides(): int
    {
        return array_sum(array_map(fn (string $grant): int => $this->owedOf($grant) < 0 ? $this->owedOf($grant) : max(0, $this->owedOf($grant) - max(0, $this->pendingOf($grant))), array_keys($this->grants)));
    }

    /**
     * What is owed to everybody, though somebody has not said that something settles what is pending
     */
    public function owed(): int
    {
        return $this->bill + array_sum(array_map(fn (string $grant): int => max(0, $this->owedOf($grant)), array_keys($this->grants)));
    }

    /**
     * Whether the ledger knows whose what is pending is. While nothing given back says that it settles it,
     * money of the grant that moved without saying so is told twice
     */
    public function isKnown(): bool
    {
        return array_all(array_keys($this->grants), function (string $grant): bool {
            $moved = array_filter($this->of($grant), static fn (array $movement): bool => $movement['kind'] !== 'received');

            return $this->pendingOf($grant) <= 0
                || array_any($moved, static fn (array $movement): bool => $movement['kind'] === 'repaid' && $movement['settled'] !== null)
                || array_all($moved, static fn (array $movement): bool => $movement['settled'] !== null);
        });
    }

    /**
     * What there is in the bank
     */
    public function cash(): int
    {
        return $this->cash + array_sum(array_map(fn (array $movement): int => $this->amountOf($movement) * ($movement['kind'] === 'received' ? 1 : -1), $this->movements));
    }

    /**
     * @return array<string, Movement>
     */
    public function of(string $grant): array
    {
        return array_filter($this->movements, static fn (array $movement): bool => $movement['grant'] === $grant);
    }

    /**
     * @param  Movement  $movement
     */
    private function amountOf(array $movement): int
    {
        return $movement['amount'] - array_sum(array_column($movement['undone'], 'amount'));
    }
}
