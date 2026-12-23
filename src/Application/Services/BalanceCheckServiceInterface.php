<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\BalanceCheckDataDTO;
use Modules\Treasury\Application\DTOs\BalanceCheckDaysDTO;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Enums\BalanceCheckRefusal;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckNotFoundException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * Comparing what an account really holds with what the ledger says of it. A difference is told and
 * kept, never entered in the ledger. Days are whole: the ledger has no hours, so a balance is
 * always that of the end of a day.
 */
interface BalanceCheckServiceInterface
{
    /**
     * Why an account cannot be checked at all, if it cannot. One switched off can: it may still
     * hold money
     *
     * @throws AccountNotFoundException
     */
    public function refusal(string $accountId): ?BalanceCheckRefusal;

    /**
     * From the first fiscal year until today, or the end of the last year when that comes before;
     * null when there is none yet
     */
    public function days(): ?BalanceCheckDaysDTO;

    /**
     * What the ledger says of an account at the end of a day
     *
     * @throws AccountNotFoundException
     */
    public function book(string $accountId, DateTimeImmutable $day): Money;

    /**
     * Whatever the state of the fiscal year: it changes no figure
     *
     * @param  Money  $seen  what the ledger said to whoever compared it, as book() gave it
     *
     * @throws AccountNotFoundException
     * @throws BalanceCheckRefusedException when the ledger does not say that any more, on a day that cannot be
     *                                      checked, for less than nothing in a cash box, or for refusal()
     * @throws InvalidArgumentException when the balance is past the cap or the note is too long
     */
    public function check(BalanceCheckDataDTO $data, Money $seen, ?string $actorId): BalanceCheck;

    /**
     * Why it cannot be deleted, if it cannot
     *
     * @throws BalanceCheckNotFoundException
     */
    public function deletionRefusal(string $id): ?BalanceCheckRefusal;

    /**
     * Its history, under the account it is of, keeps what it said
     *
     * @throws BalanceCheckNotFoundException
     * @throws BalanceCheckRefusedException unless its fiscal year is open
     */
    public function delete(string $id, ?string $actorId): void;
}
