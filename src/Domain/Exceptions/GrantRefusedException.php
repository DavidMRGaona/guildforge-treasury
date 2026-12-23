<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\GrantRefusal;

final class GrantRefusedException extends DomainException
{
    private function __construct(public readonly GrantRefusal $reason)
    {
        parent::__construct(sprintf('The change to the grant is refused (%s)', $reason->value));
    }

    public static function because(GrantRefusal $reason): self
    {
        return new self($reason);
    }
}
