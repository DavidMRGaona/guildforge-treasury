<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\OpeningRefusal;

final class OpeningRefusedException extends DomainException
{
    private function __construct(public readonly OpeningRefusal $reason)
    {
        parent::__construct(sprintf('The opening is refused (%s)', $reason->value));
    }

    public static function because(OpeningRefusal $reason): self
    {
        return new self($reason);
    }
}
