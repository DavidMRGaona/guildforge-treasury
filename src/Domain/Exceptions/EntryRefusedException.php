<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\EntryRefusal;

final class EntryRefusedException extends DomainException
{
    /**
     * @param  string|null  $entryId  which one of several it is about
     */
    private function __construct(public readonly EntryRefusal $reason, public readonly ?string $entryId = null)
    {
        parent::__construct(sprintf('The change to the ledger entry is refused (%s)', $reason->value));
    }

    public static function because(EntryRefusal $reason, ?string $entryId = null): self
    {
        return new self($reason, $entryId);
    }
}
