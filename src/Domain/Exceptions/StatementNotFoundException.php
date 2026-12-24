<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;

/**
 * An import or a line of one that is not there any more
 */
final class StatementNotFoundException extends DomainException
{
    public static function withId(string $id): self
    {
        return new self(sprintf('There is no bank statement or line with id %s', $id));
    }
}
