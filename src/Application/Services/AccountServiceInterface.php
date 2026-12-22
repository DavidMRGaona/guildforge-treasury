<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\AccountRefusedException;

/**
 * The treasury accounts. Every change waits for whoever is changing the fiscal years or the
 * settings, which name accounts, and checks its rules once it is its turn.
 */
interface AccountServiceInterface
{
    /**
     * A new account, after the others
     *
     * @throws AccountRefusedException when the name is taken
     * @throws InvalidArgumentException when the name is blank or too long, or the IBAN is not one
     */
    public function create(AccountDataDTO $data): Account;

    /**
     * Saves all its data, so it is refused when the account is not the one that was read any more
     *
     * @param  string  $read  the fingerprint of the account the change was made on
     *
     * @throws AccountNotFoundException
     * @throws AccountRefusedException when it changed meanwhile, when the name is taken, when it is switched off while the
     *                                 settings use it, or made a cash box when it opened overdrawn
     * @throws InvalidArgumentException when the name is blank or too long, or the IBAN is not one
     */
    public function update(string $id, AccountDataDTO $data, string $read): Account;

    /**
     * @throws AccountNotFoundException
     * @throws AccountRefusedException when it has been used
     */
    public function delete(string $id): void;

    /**
     * Why it cannot be deleted, if it cannot
     */
    public function deletionRefusal(string $id): ?AccountRefusal;

    /**
     * Why these data cannot be saved, if they cannot: what the panel's fields check
     *
     * @param  string|null  $id  the account edited; null for a new one
     */
    public function refusal(?string $id, AccountDataDTO $data): ?AccountRefusal;
}
