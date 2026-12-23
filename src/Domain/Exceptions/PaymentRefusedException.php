<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\PaymentRefusal;

final class PaymentRefusedException extends DomainException
{
    private function __construct(public readonly PaymentRefusal $reason)
    {
        parent::__construct(sprintf('What is asked about a payment of another module is refused (%s)', $reason->value));
    }

    public static function because(PaymentRefusal $reason): self
    {
        return new self($reason);
    }
}
