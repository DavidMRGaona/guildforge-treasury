<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\StatementStandingDTO;

/**
 * How the ledger stands beside the statements of the bank, always worked out
 */
interface StatementStandingsInterface
{
    /**
     * Of the last statement that says its final balance; null without any
     *
     * @phpstan-impure
     */
    public function of(string $accountId): ?StatementStandingDTO;

    /**
     * How many lines until a day, included, nobody has dealt with, by account; those without any are
     * left out. For whoever closes a fiscal year.
     *
     * @return array<string, int>
     */
    public function pendingUntil(DateTimeImmutable $day): array;
}
