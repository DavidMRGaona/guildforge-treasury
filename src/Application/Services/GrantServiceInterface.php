<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Exceptions\GrantLeavesMoneyException;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;

/**
 * The grants of the association. Every change leaves its trace in the history. What of the ledger is
 * of each one is written with the entries (EntryServiceInterface).
 */
interface GrantServiceInterface
{
    /**
     * @throws GrantRefusedException when its activity cannot be used
     * @throws GrantLeavesMoneyException when it is closed with money left over and nobody took that amount
     * @throws InvalidArgumentException when something in it makes no sense (Grant)
     */
    public function create(GrantDataDTO $data, ?string $actorId): Grant;

    /**
     * Saves all its data, whatever its status and the state of the fiscal years: an extension, another
     * amount or the report may come after the assembly and change no figure of a year. Only its
     * activity is fixed once an approved year has money shared to it. Closing it makes income, in the
     * first year still open, of what was left over: whoever does it says that they know how much.
     *
     * @param  string  $read  the fingerprint of the grant the change was made on
     *
     * @throws GrantNotFoundException
     * @throws GrantRefusedException
     * @throws GrantLeavesMoneyException as create()
     * @throws InvalidArgumentException as create()
     */
    public function update(string $id, GrantDataDTO $data, string $read, ?string $actorId): Grant;

    /**
     * @throws GrantNotFoundException
     * @throws GrantRefusedException when money of the ledger is shared to it
     */
    public function delete(string $id, ?string $actorId): void;

    /**
     * Why it cannot be deleted, if it cannot
     *
     * @throws GrantNotFoundException
     */
    public function deletionRefusal(string $id): ?GrantRefusal;
}
