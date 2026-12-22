<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use Modules\Treasury\Domain\Enums\PendingDirection;

/**
 * What the association had and owed when its first fiscal year started. The social fund is the
 * difference, always worked out from here and never stored, so it cannot drift from its parts.
 */
final readonly class Opening
{
    /**
     * @param  list<OpeningBalance>  $balances
     * @param  list<EquityPosition>  $equity
     * @param  list<Pending>  $pendings
     */
    public function __construct(
        public array $balances,
        public array $equity,
        public array $pendings,
    ) {}

    /**
     * What the accounts held
     */
    public function treasury(): Money
    {
        return Money::sum(array_map(static fn (OpeningBalance $balance): Money => $balance->amount, $this->balances));
    }

    /**
     * What it had: the accounts, the deposits it gave and what it had yet to collect
     */
    public function assets(): Money
    {
        return $this->treasury()->plus($this->equityWhere(owed: false))->plus($this->pendingsTo(PendingDirection::Receivable));
    }

    /**
     * What it owed: loans, money held for others and what it had yet to pay
     */
    public function debts(): Money
    {
        return $this->equityWhere(owed: true)->plus($this->pendingsTo(PendingDirection::Payable));
    }

    public function socialFund(): Money
    {
        return $this->assets()->minus($this->debts());
    }

    /**
     * What tells whether somebody changed it since it was read: the same for two openings that say
     * the same of every account, loan, deposit, fund and pending, ids included
     */
    public function fingerprint(): string
    {
        $balances = [];

        foreach ($this->balances as $balance) {
            // One that held nothing is as one not said
            if ($balance->amount->cents !== 0) {
                $balances[$balance->accountId] = $balance->amount->cents;
            }
        }

        ksort($balances);

        return hash('sha256', serialize([
            $balances,
            array_map(static fn (EquityPosition $position): array => [$position->categoryId, $position->kind->value, $position->name->value, $position->amount->cents], $this->equity),
            array_map(static fn (Pending $pending): array => [$pending->id, $pending->direction->value, $pending->concept, $pending->amount->cents], $this->pendings),
        ]));
    }

    /**
     * What changes from this opening to another, both as stored: a loan or a pending is the same
     * one while it keeps its id
     *
     * @param  array<string, string>  $accountNames  by account id
     * @return list<FieldChange>
     */
    public function changesTo(self $after, array $accountNames): array
    {
        $changes = [];
        $accounts = array_map(static fn (OpeningBalance $balance): string => $balance->accountId, [...$this->balances, ...$after->balances]);

        foreach (array_unique($accounts) as $accountId) {
            $changes[] = new FieldChange('balance', (string) $this->balanceOf($accountId)->cents, (string) $after->balanceOf($accountId)->cents, $accountNames[$accountId] ?? null);
        }

        [$before, $now] = [$this->equityById(), $after->equityById()];

        foreach ([...$before, ...$now] as $id => $position) {
            [$from, $to, $name] = [$before[$id] ?? null, $now[$id] ?? null, ($before[$id] ?? $position)->name->value];
            $changes[] = new FieldChange('equity_name', $from?->name->value, $to?->name->value, $name);
            $changes[] = new FieldChange('equity_kind', $from?->kind->value, $to?->kind->value, $name);
            $changes[] = new FieldChange('equity_amount', $this->cents($from?->amount), $this->cents($to?->amount), $name);
        }

        [$before, $now] = [$this->pendingsById(), $after->pendingsById()];

        foreach ([...$before, ...$now] as $id => $pending) {
            [$from, $to, $name] = [$before[$id] ?? null, $now[$id] ?? null, ($before[$id] ?? $pending)->concept];
            $changes[] = new FieldChange('pending_concept', $from?->concept, $to?->concept, $name);
            $changes[] = new FieldChange('pending_direction', $from?->direction->value, $to?->direction->value, $name);
            $changes[] = new FieldChange('pending_amount', $this->cents($from?->amount), $this->cents($to?->amount), $name);
        }

        return FieldChange::real($changes);
    }

    public function balanceOf(string $accountId): Money
    {
        foreach ($this->balances as $balance) {
            if ($balance->accountId === $accountId) {
                return $balance->amount;
            }
        }

        return Money::zero();
    }

    /**
     * @return array<string, EquityPosition>
     */
    private function equityById(): array
    {
        $byId = [];

        foreach ($this->equity as $position) {
            $byId[(string) $position->categoryId] = $position;
        }

        return $byId;
    }

    /**
     * @return array<string, Pending>
     */
    private function pendingsById(): array
    {
        $byId = [];

        foreach ($this->pendings as $pending) {
            $byId[(string) $pending->id] = $pending;
        }

        return $byId;
    }

    private function cents(?Money $amount): ?string
    {
        return $amount instanceof Money ? (string) $amount->cents : null;
    }

    private function equityWhere(bool $owed): Money
    {
        return Money::sum(array_map(
            static fn (EquityPosition $position): Money => $position->amount,
            array_filter($this->equity, static fn (EquityPosition $position): bool => $position->kind->isOwed() === $owed),
        ));
    }

    private function pendingsTo(PendingDirection $direction): Money
    {
        return Money::sum(array_map(
            static fn (Pending $pending): Money => $pending->amount,
            array_filter($this->pendings, static fn (Pending $pending): bool => $pending->direction === $direction),
        ));
    }
}
