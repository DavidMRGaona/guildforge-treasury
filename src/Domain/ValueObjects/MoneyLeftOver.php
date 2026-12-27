<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

/**
 * What is left of a grant when it is closed: money that came in and nobody spent on it, or over what
 * was granted, and not given back. What the opening had to be collected and has not come in is told
 * apart: nobody has it, so nobody can claim it.
 */
final readonly class MoneyLeftOver
{
    /**
     * @param  Money  $counts  what was a debt and is income of one closed
     * @param  Money  $ofTheOpening  what the first year had already: it is in the social fund and never income again
     * @param  Money  $toCome  what the opening had to be collected and is still pending
     * @param  Money  $countsToCome  what of $toCome was a debt too, and is income of one closed without having come in
     */
    private function __construct(
        public Money $counts,
        public Money $ofTheOpening,
        public Money $toCome,
        public Money $countsToCome,
    ) {}

    /**
     * The accounts have what is still to come as if it were there. It is of the opening, so that is
     * what is missing first of what they say is left.
     *
     * @param  Money  $letGo  what closing it makes income of, in the accounts
     * @param  Money  $ofTheOpening  what is left of the opening, in the accounts
     */
    public static function of(Money $letGo, Money $ofTheOpening, Money $toCome): self
    {
        $missing = max(0, $toCome->minus($ofTheOpening)->cents);
        $counts = Money::fromCents(max(0, $letGo->cents - $missing));

        return new self($counts, Money::fromCents(max(0, $ofTheOpening->minus($toCome)->cents)), $toCome, $letGo->minus($counts));
    }

    public function isNothing(): bool
    {
        return array_all($this->toArray(), static fn (int $cents): bool => $cents === 0);
    }

    /**
     * Whether there is money that came in: what may have to be given back
     */
    public function isThere(): bool
    {
        return $this->counts->isPositive() || $this->ofTheOpening->isPositive();
    }

    public function sameAs(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * Whether there is more of anything than what somebody was told already
     */
    public function exceeds(self $told): bool
    {
        $before = $told->toArray();

        return array_any($this->toArray(), static fn (int $cents, string $part): bool => $cents > $before[$part]);
    }

    /**
     * @return array{counts: int, of_the_opening: int, to_come: int, counts_to_come: int} in cents
     */
    public function toArray(): array
    {
        return [
            'counts' => $this->counts->cents,
            'of_the_opening' => $this->ofTheOpening->cents,
            'to_come' => $this->toCome->cents,
            'counts_to_come' => $this->countsToCome->cents,
        ];
    }

    /**
     * As toArray() left it; what cannot be read is nothing
     *
     * @param  array<mixed>  $cents
     */
    public static function fromArray(array $cents): self
    {
        $part = static fn (string $key): Money => Money::fromCents(is_int($cents[$key] ?? null) ? $cents[$key] : 0);

        return new self($part('counts'), $part('of_the_opening'), $part('to_come'), $part('counts_to_come'));
    }
}
