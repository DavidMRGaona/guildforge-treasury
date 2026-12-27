<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\VoucherArchiveRefusal;

final class VoucherArchiveRefusedException extends DomainException
{
    private function __construct(public readonly VoucherArchiveRefusal $reason)
    {
        parent::__construct('No ZIP of vouchers is prepared: '.$reason->value);
    }

    public static function because(VoucherArchiveRefusal $reason): self
    {
        return new self($reason);
    }
}
