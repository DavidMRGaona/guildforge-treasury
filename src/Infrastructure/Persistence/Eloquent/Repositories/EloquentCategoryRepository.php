<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;

final readonly class EloquentCategoryRepository implements CategoryRepositoryInterface
{
    public function find(string $id): ?Category
    {
        return $this->toEntity(TreasuryCategoryModel::query()->find($id));
    }

    public function reserved(ReservedCategory $reserved): ?Category
    {
        return $this->toEntity(TreasuryCategoryModel::query()->where('reserved', $reserved->value)->first());
    }

    public function save(Category $category): void
    {
        $model = TreasuryCategoryModel::query()->find($category->id) ?? (new TreasuryCategoryModel)->forceFill(['id' => $category->id]);
        $model->fill([
            'name' => $category->name->value,
            'type' => $category->type->value,
            'model_line' => $category->line?->value,
            'equity_kind' => $category->equityKind?->value,
            'is_prize' => $category->isPrize,
            'is_active' => $category->isActive,
            'reserved' => $category->reserved?->value,
        ])->save();
    }

    public function delete(string $id): void
    {
        TreasuryCategoryModel::query()->whereKey($id)->delete();
    }

    /**
     * Compared in PHP: lower() in SQLite only folds ASCII, and the list is short
     */
    public function nameTaken(CatalogueName $name, ?string $exceptId = null): bool
    {
        return TreasuryCategoryModel::query()
            ->when($exceptId !== null, static fn ($query) => $query->whereKeyNot($exceptId))
            ->pluck('name')
            ->contains(static fn (string $other): bool => mb_strtolower($other) === $name->comparisonKey());
    }

    private function toEntity(?TreasuryCategoryModel $model): ?Category
    {
        if (! $model instanceof TreasuryCategoryModel) {
            return null;
        }

        return new Category(
            id: $model->id,
            name: CatalogueName::fromString($model->name),
            type: CategoryType::from($model->type),
            line: $model->model_line === null ? null : ModelLine::from($model->model_line),
            equityKind: $model->equity_kind === null ? null : EquityKind::from($model->equity_kind),
            isPrize: $model->is_prize,
            isActive: $model->is_active,
            reserved: $model->reserved === null ? null : ReservedCategory::from($model->reserved),
        );
    }
}
