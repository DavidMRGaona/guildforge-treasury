<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\EntryRefusal;

final class EntryRefusedException extends DomainException
{
    private function __construct(public readonly EntryRefusal $reason)
    {
        parent::__construct(sprintf('The change to the ledger entry is refused (%s)', $reason->value));
    }

    public static function because(EntryRefusal $reason): self
    {
        return new self($reason);
    }
}
