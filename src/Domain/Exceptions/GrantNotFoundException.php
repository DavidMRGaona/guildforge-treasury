<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;

final class GrantNotFoundException extends DomainException
{
    public static function withId(string $id): self
    {
        return new self(sprintf('There is no grant with the id "%s"', $id));
    }
}
