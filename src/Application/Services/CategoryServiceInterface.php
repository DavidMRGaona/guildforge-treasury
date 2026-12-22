<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Enums\CategoryRefusal;
use Modules\Treasury\Domain\Exceptions\CategoryNotFoundException;
use Modules\Treasury\Domain\Exceptions\CategoryRefusedException;

/**
 * The categories («partidas»). Every change waits for whoever is changing the opening, which has
 * categories of its own, and checks its rules once it is its turn.
 */
interface CategoryServiceInterface
{
    /**
     * @throws CategoryRefusedException when the name is taken
     * @throws InvalidArgumentException when the name is blank or too long, or the line or the kind
     *                                  of equity is missing or not of its type
     */
    public function create(CategoryDataDTO $data): Category;

    /**
     * Saves all its data, so it is refused when the category is not the one that was read any more.
     * The opening says the names of its own: renaming one of them is told in its history.
     *
     * @param  string  $read  the fingerprint of the category the change was made on
     *
     * @throws CategoryNotFoundException
     * @throws CategoryRefusedException
     * @throws InvalidArgumentException as create()
     */
    public function update(string $id, CategoryDataDTO $data, string $read, ?string $actorId): Category;

    /**
     * @throws CategoryNotFoundException
     * @throws CategoryRefusedException when it is reserved or has been used
     */
    public function delete(string $id): void;

    /**
     * Why it cannot be deleted, if it cannot
     *
     * @throws CategoryNotFoundException
     */
    public function deletionRefusal(string $id): ?CategoryRefusal;

    /**
     * Why its type (and with it its line or its kind of equity) is fixed, if it is
     *
     * @throws CategoryNotFoundException
     */
    public function typeRefusal(string $id): ?CategoryRefusal;
}
