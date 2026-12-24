<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use RuntimeException;

/**
 * What a year was closed with is not there, or cannot be read. Nothing is worked out in its place:
 * that would show as approved what nobody approved.
 */
final class AnnualAccountsUnavailableException extends RuntimeException
{
    public static function ofYear(string $fiscalYearId): self
    {
        return new self(sprintf('What the fiscal year "%s" was closed with cannot be read', $fiscalYearId));
    }
}
