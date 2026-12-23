<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;

interface ActivityRepositoryInterface
{
    public function find(string $id): ?Activity;

    /**
     * What each one is called, by id
     *
     * @return array<string, string>
     */
    public function names(): array;

    public function save(Activity $activity): void;

    public function delete(string $id): void;

    /**
     * Whether another activity has the name, ignoring capitals
     */
    public function nameTaken(CatalogueName $name, ?string $exceptId = null): bool;
}
