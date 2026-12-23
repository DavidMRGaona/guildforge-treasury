<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\BalanceCheckRefusal;

final class BalanceCheckRefusedException extends DomainException
{
    private function __construct(public readonly BalanceCheckRefusal $reason)
    {
        parent::__construct(sprintf('The change to the balance check is refused (%s)', $reason->value));
    }

    public static function because(BalanceCheckRefusal $reason): self
    {
        return new self($reason);
    }
}
