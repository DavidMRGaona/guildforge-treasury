<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;

interface CategoryRepositoryInterface
{
    public function find(string $id): ?Category;

    /**
     * The one with the name, ignoring capitals
     */
    public function named(CatalogueName $name): ?Category;

    /**
     * Null only while the usual categories have not been created
     */
    public function reserved(ReservedCategory $reserved): ?Category;

    /**
     * What each one is called, by id
     *
     * @return array<string, string>
     */
    public function names(): array;

    public function save(Category $category): void;

    public function delete(string $id): void;

    /**
     * Whether another category has the name, ignoring capitals
     */
    public function nameTaken(CatalogueName $name, ?string $exceptId = null): bool;
}
