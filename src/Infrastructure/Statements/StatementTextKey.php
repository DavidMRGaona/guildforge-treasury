<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use Modules\Treasury\Domain\ValueObjects\StatementText;

/**
 * What tells two lines that say the same once their text is forgotten: a hash with the key of the
 * site, so nobody who reads the table can try names on it.
 */
final readonly class StatementTextKey
{
    public static function of(#[\SensitiveParameter] string $clean): string
    {
        return hash_hmac('sha256', StatementText::comparable($clean), 'treasury-statements|'.config()->string('app.key'));
    }
}
