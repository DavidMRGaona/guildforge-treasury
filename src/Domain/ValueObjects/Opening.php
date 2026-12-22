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

    public function balanceOf(string $accountId): Money
    {
        foreach ($this->balances as $balance) {
            if ($balance->accountId === $accountId) {
                return $balance->amount;
            }
        }

        return Money::zero();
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
