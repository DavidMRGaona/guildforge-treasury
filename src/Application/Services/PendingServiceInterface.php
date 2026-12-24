<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\PendingDataDTO;
use Modules\Treasury\Application\DTOs\WriteOffDataDTO;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Entities\WriteOff;
use Modules\Treasury\Domain\Exceptions\PendingNotFoundException;
use Modules\Treasury\Domain\Exceptions\PendingRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * What a fiscal year leaves to collect and to pay when it ends. It counts in the result of that year,
 * while the year is open, and stays when a closed year is reopened. The entries that settle it are
 * written through EntryServiceInterface.
 */
interface PendingServiceInterface
{
    /**
     * @throws PendingRefusedException
     * @throws InvalidArgumentException when a text or the amount is not valid
     */
    public function create(string $fiscalYearId, PendingDataDTO $data, ?string $actorId): PendingItem;

    /**
     * @param  string  $read  PendingItem::fingerprint() of the one the form was filled with
     *
     * @throws PendingNotFoundException
     * @throws PendingRefusedException
     * @throws InvalidArgumentException when a text or the amount is not valid
     */
    public function update(string $id, PendingDataDTO $data, string $read, ?string $actorId): PendingItem;

    /**
     * @param  string  $read  as in update()
     *
     * @throws PendingNotFoundException
     * @throws PendingRefusedException
     */
    public function delete(string $id, string $read, ?string $actorId): void;

    /**
     * The open years it may be given up in, the oldest first
     *
     * @return list<FiscalYear>
     *
     * @throws PendingNotFoundException
     */
    public function writeOffYears(string $id): array;

    /**
     * Gives up all that is left of it («dar de baja»): it counts in the result of the year said
     *
     * @param  Money  $left  what was left when it was read
     *
     * @throws PendingNotFoundException
     * @throws PendingRefusedException
     * @throws InvalidArgumentException when it does not say why
     */
    public function writeOff(string $id, WriteOffDataDTO $data, Money $left, ?string $actorId): WriteOff;

    /**
     * What was given up is pending again, while the year it counted in is open
     *
     * @throws PendingNotFoundException when it is not there any more
     * @throws PendingRefusedException
     */
    public function undoWriteOff(string $writeOffId, ?string $actorId): void;
}
