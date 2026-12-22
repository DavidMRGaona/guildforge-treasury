<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\AccountChecksDTO;
use Modules\Treasury\Application\DTOs\BalanceCheckStandingDTO;
use Modules\Treasury\Domain\Entities\Account;

/**
 * How the balance checks stand against the ledger as it is now, whatever it said when they were
 * made: one squares again once the missing entry is there, and does not any more when an older
 * entry changes. Never stored. Of several of the same account and day, only the last one made counts.
 */
interface BalanceCheckStandingsInterface
{
    /**
     * @return array<string, BalanceCheckStandingDTO> by the id of the check
     */
    public function ofAccount(string $accountId): array;

    /**
     * @return array<string, AccountChecksDTO> by the id of the account; those never checked are left out
     */
    public function summaries(): array;

    /**
     * The accounts that no check of that very day squares with: the active ones, and those switched
     * off that held something then. The one the settings keep for payments not classified yet is left
     * out: there is nothing behind it to check.
     *
     * @return list<Account>
     */
    public function uncheckedOn(DateTimeImmutable $day): array;
}
