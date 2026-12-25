<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use RuntimeException;

/**
 * A text could not be looked into: never taken for one that does not say the name. It never carries the text.
 */
final class UnreadableTextException extends RuntimeException
{
    public static function because(string $error): self
    {
        return new self('A text of the treasury could not be looked into: '.$error);
    }
}
