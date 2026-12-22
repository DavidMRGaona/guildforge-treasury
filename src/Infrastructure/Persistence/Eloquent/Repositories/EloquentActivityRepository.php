<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\RecordLink;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;

final readonly class EloquentActivityRepository implements ActivityRepositoryInterface
{
    public function find(string $id): ?Activity
    {
        $model = TreasuryActivityModel::query()->find($id);

        return $model instanceof TreasuryActivityModel ? new Activity(
            id: $model->id,
            name: CatalogueName::fromString($model->name),
            description: $model->description,
            startsOn: $this->day($model->starts_on),
            endsOn: $this->day($model->ends_on),
            link: $model->link_type === null || $model->link_id === null ? null : new RecordLink($model->link_type, $model->link_id),
            isArchived: $model->is_archived,
        ) : null;
    }

    public function names(): array
    {
        $names = [];

        foreach (TreasuryActivityModel::query()->get(['id', 'name']) as $activity) {
            $names[$activity->id] = $activity->name;
        }

        return $names;
    }

    public function save(Activity $activity): void
    {
        $model = TreasuryActivityModel::query()->find($activity->id) ?? (new TreasuryActivityModel)->forceFill(['id' => $activity->id]);
        $model->fill([
            'name' => $activity->name->value,
            'description' => $activity->description,
            'starts_on' => $activity->startsOn?->format('Y-m-d'),
            'ends_on' => $activity->endsOn?->format('Y-m-d'),
            'link_type' => $activity->link?->type,
            'link_id' => $activity->link?->id,
            'is_archived' => $activity->isArchived,
        ])->save();
    }

    public function delete(string $id): void
    {
        TreasuryActivityModel::query()->whereKey($id)->delete();
    }

    public function nameTaken(CatalogueName $name, ?string $exceptId = null): bool
    {
        // Compared in PHP: lower() in SQLite only folds ASCII, and the list is short
        return array_any($this->names(), static fn (string $taken, string $id): bool => $id !== $exceptId && mb_strtolower($taken) === $name->comparisonKey());
    }

    private function day(?Carbon $day): ?DateTimeImmutable
    {
        return $day instanceof Carbon ? new DateTimeImmutable($day->format('Y-m-d')) : null;
    }
}
