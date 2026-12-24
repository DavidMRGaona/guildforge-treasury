<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\StatementRefusal;

final class StatementRefusedException extends DomainException
{
    /**
     * @param  string|null  $name  of the account it is really of, or of the entry that stays
     */
    private function __construct(public readonly StatementRefusal $reason, public readonly ?string $name)
    {
        parent::__construct(sprintf('What is asked of the bank statement is refused (%s)', $reason->value));
    }

    public static function because(StatementRefusal $reason, ?string $name = null): self
    {
        return new self($reason, $name);
    }
}
