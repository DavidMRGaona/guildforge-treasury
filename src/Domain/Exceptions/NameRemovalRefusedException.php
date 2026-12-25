<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\NameRemovalRefusal;

final class NameRemovalRefusedException extends DomainException
{
    private function __construct(public readonly NameRemovalRefusal $reason)
    {
        parent::__construct(sprintf('Taking a name out is refused (%s)', $reason->value));
    }

    public static function because(NameRemovalRefusal $reason): self
    {
        return new self($reason);
    }
}
