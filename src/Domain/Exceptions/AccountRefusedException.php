<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\AccountRefusal;

final class AccountRefusedException extends DomainException
{
    private function __construct(public readonly AccountRefusal $reason)
    {
        parent::__construct(sprintf('The change to the account is refused (%s)', $reason->value));
    }

    public static function because(AccountRefusal $reason): self
    {
        return new self($reason);
    }
}
