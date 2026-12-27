<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\ValueObjects\MoneyLeftOver;

/**
 * A grant is not closed with money left over until whoever closes it has been told how much and takes
 * it: this says how much there is now
 */
final class GrantLeavesMoneyException extends DomainException
{
    private function __construct(public readonly MoneyLeftOver $left)
    {
        parent::__construct('The grant is closed with money left over, and nobody has taken that amount');
    }

    public static function with(MoneyLeftOver $left): self
    {
        return new self($left);
    }
}
