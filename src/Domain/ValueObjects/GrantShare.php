<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\ValueObjects;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\GrantShareKind;

/**
 * The part of an entry that is of a grant
 */
final readonly class GrantShare
{
    /**
     * @throws InvalidArgumentException when the amount is not above zero
     */
    public function __construct(
        public string $grantId,
        public GrantShareKind $kind,
        public Money $amount,
    ) {
        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('A share is above zero');
        }
    }

    public function sameAs(?self $other): bool
    {
        return $other instanceof self && $this->grantId === $other->grantId && $this->kind === $other->kind && $this->amount->cents === $other->amount->cents;
    }
}
