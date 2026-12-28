<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * What there was of a grant before the first fiscal year started, when it was under way already. Its
 * money is in the opening of that year, in the accounts or still to be collected, so the ledger
 * never says it again: it is told here for the figures of the grant to be whole.
 */
final readonly class GrantBefore
{
    /** @var list<string> in the same order whichever way they were given, each once */
    public array $pendingIds;

    /**
     * @param  Money|null  $received  what had come in, less what of it had been given back; none when nothing had
     * @param  Money|null  $spent  what had been spent of it
     * @param  list<string>  $pendingIds  what of the opening is money of it. Whatever settles what was to be collected comes in of the grant; what was to be paid is what was left without spending
     *
     * @throws InvalidArgumentException when an amount is not above zero or is past the cap
     */
    public function __construct(
        public ?Money $received = null,
        public ?Money $spent = null,
        array $pendingIds = [],
    ) {
        foreach ([$received, $spent] as $amount) {
            if ($amount instanceof Money && (! $amount->isPositive() || ! $amount->isWithinCap())) {
                throw new InvalidArgumentException('What there was before is above zero and up to the cap');
            }
        }

        $pendingIds = array_values(array_unique($pendingIds));
        sort($pendingIds);
        $this->pendingIds = $pendingIds;
    }

    public function isNothing(): bool
    {
        return ! $this->received instanceof Money && ! $this->spent instanceof Money && $this->pendingIds === [];
    }

    /**
     * What was left without spending; below zero when more had been spent
     *
     * @param  Money  $toCollect  what the opening had to be collected of it
     */
    public function left(Money $toCollect): Money
    {
        return ($this->received ?? Money::zero())->plus($toCollect)->minus($this->spent ?? Money::zero());
    }

    /**
     * What it says, to tell it from another
     *
     * @return array{int|null, int|null, list<string>}
     */
    public function state(): array
    {
        return [$this->received?->cents, $this->spent?->cents, $this->pendingIds];
    }

    /**
     * @param  array<string, string>  $names  of the pendings, by id
     * @return list<FieldChange>
     */
    public function changesTo(self $after, array $names): array
    {
        $cents = static fn (?Money $amount): ?string => $amount instanceof Money ? (string) $amount->cents : null;
        $told = ToldApart::names([...$this->pendingIds, ...$after->pendingIds], $names);

        return FieldChange::real([
            new FieldChange('received_before', $cents($this->received), $cents($after->received)),
            new FieldChange('spent_before', $cents($this->spent), $cents($after->spent)),
            new FieldChange('opening_pendings', $this->pendingsAs($told), $after->pendingsAs($told)),
        ]);
    }

    /**
     * @param  array<string, string>  $names
     */
    private function pendingsAs(array $names): ?string
    {
        $told = array_intersect_key($names, array_flip($this->pendingIds));
        sort($told);

        return $told === [] ? null : implode(', ', $told);
    }
}
