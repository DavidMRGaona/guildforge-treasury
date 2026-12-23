<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\ActivityRefusedException;

/**
 * What the association organizes, that income and expenses are of. Every change is kept in the
 * history with who made it.
 */
interface ActivityServiceInterface
{
    /**
     * @param  string|null  $actorId  who adds it: it links only to what they may see
     *
     * @throws ActivityRefusedException when the name is taken or the record cannot be linked
     * @throws InvalidArgumentException when the name is blank, a text is too long or it ends before
     *                                  it starts
     */
    public function create(ActivityDataDTO $data, ?string $actorId): Activity;

    /**
     * Saves all its data, so it is refused when the activity is not the one that was read any more.
     * The record it was linked to already stays though it cannot be seen now.
     *
     * @param  string  $read  the fingerprint of the activity the change was made on
     *
     * @throws ActivityNotFoundException
     * @throws ActivityRefusedException
     * @throws InvalidArgumentException as create()
     */
    public function update(string $id, ActivityDataDTO $data, string $read, ?string $actorId): Activity;

    /**
     * It stops being offered and stays as it is; done already, nothing happens
     *
     * @throws ActivityNotFoundException
     */
    public function archive(string $id, ?string $actorId): void;

    /**
     * Undoes archive()
     *
     * @throws ActivityNotFoundException
     */
    public function recover(string $id, ?string $actorId): void;

    /**
     * @throws ActivityNotFoundException
     * @throws ActivityRefusedException when it has been used
     */
    public function delete(string $id, ?string $actorId): void;

    /**
     * Why it cannot be deleted, if it cannot
     *
     * @throws ActivityNotFoundException
     */
    public function deletionRefusal(string $id): ?ActivityRefusal;
}
