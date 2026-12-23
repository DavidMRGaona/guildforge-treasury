<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\BudgetRefusal;

final class BudgetRefusedException extends DomainException
{
    private function __construct(public readonly BudgetRefusal $reason)
    {
        parent::__construct(sprintf('The change to the budget is refused (%s)', $reason->value));
    }

    public static function because(BudgetRefusal $reason): self
    {
        return new self($reason);
    }
}
