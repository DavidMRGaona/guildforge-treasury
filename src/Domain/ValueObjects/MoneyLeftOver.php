<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

/**
 * What is left of a grant when it is closed: money nobody spent on it, or over what was granted, and
 * not given back
 */
final readonly class MoneyLeftOver
{
    /**
     * @param  Money  $counts  what was a debt and closing it makes income of
     * @param  Money  $ofTheOpening  what the first year had already: it is in the social fund and never income again
     */
    public function __construct(
        public Money $counts,
        public Money $ofTheOpening,
    ) {}

    public function isNothing(): bool
    {
        return $this->counts->cents === 0 && $this->ofTheOpening->cents === 0;
    }

    public function sameAs(self $other): bool
    {
        return $this->counts->cents === $other->counts->cents && $this->ofTheOpening->cents === $other->ofTheOpening->cents;
    }
}
