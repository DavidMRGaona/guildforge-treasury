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
     * @param  list<string>  $pendingIds  what the opening had to be collected and is money of it: whatever settles it comes in of the grant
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
        $told = $this->apart(array_intersect_key($names, array_flip([...$this->pendingIds, ...$after->pendingIds])));

        return FieldChange::real([
            new FieldChange('received_before', $cents($this->received), $cents($after->received)),
            new FieldChange('spent_before', $cents($this->spent), $cents($after->spent)),
            new FieldChange('opening_pendings', $this->pendingsAs($told), $after->pendingsAs($told)),
        ]);
    }

    /**
     * Two of the opening may be called the same, and one is not the other
     *
     * @param  array<string, string>  $names
     * @return array<string, string>
     */
    private function apart(array $names): array
    {
        ksort($names);
        $times = array_count_values($names);
        $seen = [];

        foreach ($names as $id => $name) {
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            $names[$id] = $times[$name] > 1 ? $name.' ('.$seen[$name].')' : $name;
        }

        return $names;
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
