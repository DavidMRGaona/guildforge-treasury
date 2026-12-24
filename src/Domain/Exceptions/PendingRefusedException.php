<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\PendingRefusal;

final class PendingRefusedException extends DomainException
{
    private function __construct(public readonly PendingRefusal $reason)
    {
        parent::__construct(sprintf('The change to what is pending is refused (%s)', $reason->value));
    }

    public static function because(PendingRefusal $reason): self
    {
        return new self($reason);
    }
}
