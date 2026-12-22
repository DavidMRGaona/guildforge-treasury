<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;

final class FiscalYearRefusedException extends DomainException
{
    private function __construct(public readonly FiscalYearRefusal $reason)
    {
        parent::__construct(sprintf('The change to the fiscal years is refused (%s)', $reason->value));
    }

    public static function because(FiscalYearRefusal $reason): self
    {
        return new self($reason);
    }
}
