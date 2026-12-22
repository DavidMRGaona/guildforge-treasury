<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\ActivityRefusal;

final class ActivityRefusedException extends DomainException
{
    private function __construct(public readonly ActivityRefusal $reason)
    {
        parent::__construct(sprintf('The change to the activity is refused (%s)', $reason->value));
    }

    public static function because(ActivityRefusal $reason): self
    {
        return new self($reason);
    }
}
