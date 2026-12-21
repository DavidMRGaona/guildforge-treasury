<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\SettingsRefusal;

final class SettingsRefusedException extends DomainException
{
    private function __construct(public readonly SettingsRefusal $reason)
    {
        parent::__construct(sprintf('The settings are refused (%s)', $reason->value));
    }

    public static function because(SettingsRefusal $reason): self
    {
        return new self($reason);
    }
}
