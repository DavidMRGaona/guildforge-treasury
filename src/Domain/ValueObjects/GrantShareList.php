<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\GrantShareKind;

/**
 * How an entry is shared among grants, one part each at most. What is left is of none.
 */
final readonly class GrantShareList
{
    public const int MAX = 20;

    /**
     * @param  list<GrantShare>  $shares
     *
     * @throws InvalidArgumentException when a grant is there twice, or there are more than MAX
     */
    public function __construct(public array $shares = [])
    {
        if (count($shares) > self::MAX || count($this->byGrant()) < count($shares)) {
            throw new InvalidArgumentException('An entry is shared among a few grants, each of them once');
        }
    }

    public function total(): Money
    {
        return Money::sum(array_map(static fn (GrantShare $share): Money => $share->amount, $this->shares));
    }

    /**
     * What is given back of them
     */
    public function repaid(): Money
    {
        return Money::sum(array_values(array_map(static fn (GrantShare $share): Money => $share->amount, array_filter($this->shares, static fn (GrantShare $share): bool => $share->kind === GrantShareKind::Repaid))));
    }

    /**
     * Whether an entry shared so may settle something pending: one that only pays, or that gives back
     * money of one grant alone, or nobody would know whose it was
     */
    public function maySettle(): bool
    {
        return array_all($this->shares, static fn (GrantShare $share): bool => $share->kind === GrantShareKind::Spent)
            || (count($this->shares) === 1 && $this->shares[0]->kind === GrantShareKind::Repaid);
    }

    /**
     * @return array<string, GrantShare>
     */
    public function byGrant(): array
    {
        $byGrant = [];
        foreach ($this->shares as $share) {
            $byGrant[$share->grantId] = $share;
        }

        return $byGrant;
    }

    /**
     * With this one in place of the one its grant had
     */
    public function with(GrantShare $share): self
    {
        return new self(array_values([...$this->byGrant(), $share->grantId => $share]));
    }

    /**
     * What it says, the same for the same shares in any order
     *
     * @return list<array{string, string, int}>
     */
    public function state(): array
    {
        $state = array_map(static fn (GrantShare $share): array => [$share->grantId, $share->kind->value, $share->amount->cents], $this->shares);
        sort($state);

        return $state;
    }

    /**
     * What changes from these to others, each kind of share told apart
     *
     * @param  array<string, string>  $names  of the grants, by id
     * @return list<FieldChange>
     */
    public function changesTo(self $after, array $names): array
    {
        [$before, $now] = [$this->byGrant(), $after->byGrant()];
        $changes = [];
        foreach (array_keys([...$before, ...$now]) as $grantId) {
            foreach (GrantShareKind::cases() as $kind) {
                $changes[] = new FieldChange('grant_'.$kind->value, $this->cents($before[$grantId] ?? null, $kind), $this->cents($now[$grantId] ?? null, $kind), $names[$grantId] ?? null);
            }
        }

        return FieldChange::real($changes);
    }

    private function cents(?GrantShare $share, GrantShareKind $kind): ?string
    {
        return $share?->kind === $kind ? (string) $share->amount->cents : null;
    }
}
