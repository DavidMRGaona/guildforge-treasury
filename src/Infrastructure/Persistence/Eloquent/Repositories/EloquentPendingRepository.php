<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Entities\WriteOff;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryWriteOffModel;

final readonly class EloquentPendingRepository implements PendingRepositoryInterface
{
    public function find(string $id): ?PendingItem
    {
        return $this->toEntity(TreasuryPendingModel::query()->find($id));
    }

    public function lock(string $id): ?PendingItem
    {
        return $this->toEntity(TreasuryPendingModel::query()->lockForUpdate()->find($id));
    }

    public function names(): array
    {
        $names = [];

        foreach (TreasuryPendingModel::query()->get(['id', 'concept']) as $pending) {
            $names[$pending->id] = $pending->concept;
        }

        return $names;
    }

    public function save(PendingItem $pending): void
    {
        $model = TreasuryPendingModel::query()->find($pending->id) ?? (new TreasuryPendingModel)->forceFill([
            'id' => $pending->id,
            'sort' => (int) TreasuryPendingModel::query()->where('fiscal_year_id', $pending->fiscalYearId)->max('sort') + 1,
        ]);
        $model->fill([
            'fiscal_year_id' => $pending->fiscalYearId,
            'origin' => $pending->origin->value,
            'direction' => $pending->direction->value,
            'concept' => $pending->concept,
            'amount_cents' => $pending->amount->cents,
            'category_id' => $pending->categoryId,
            'activity_id' => $pending->activityId,
            'grant_id' => $pending->grantId,
        ])->save();
    }

    public function delete(string $id): void
    {
        TreasuryPendingModel::query()->whereKey($id)->delete();
    }

    public function settledOf(string $id, ?string $exceptEntryId = null): Money
    {
        // Every entry of the same pending has the same sign, and what undoes one the other
        $byEntries = abs((int) TreasuryEntryModel::query()
            ->where('settles_pending_id', $id)
            ->when($exceptEntryId !== null, static fn (Builder $query): Builder => $query->whereKeyNot($exceptEntryId))
            ->sum('settled_cents'));

        return Money::fromCents($byEntries + (int) TreasuryWriteOffModel::query()->where('pending_id', $id)->sum('amount_cents'));
    }

    public function isUsed(string $id): bool
    {
        return TreasuryEntryModel::query()->where('settles_pending_id', $id)->exists()
            || TreasuryWriteOffModel::query()->where('pending_id', $id)->exists();
    }

    public function anyInYear(string $fiscalYearId): bool
    {
        return TreasuryPendingModel::query()->where('fiscal_year_id', $fiscalYearId)->where('origin', PendingOrigin::Closing->value)->exists()
            || TreasuryWriteOffModel::query()->where('fiscal_year_id', $fiscalYearId)->exists();
    }

    public function anyWithCategory(string $categoryId): bool
    {
        return TreasuryPendingModel::query()->where('category_id', $categoryId)->exists()
            || TreasuryWriteOffModel::query()->where('category_id', $categoryId)->exists();
    }

    public function anyOfActivity(string $activityId): bool
    {
        return TreasuryPendingModel::query()->where('activity_id', $activityId)->exists();
    }

    public function anyPaidByGrant(string $grantId): bool
    {
        return TreasuryPendingModel::query()->where('grant_id', $grantId)->where('direction', PendingDirection::Payable->value)->exists();
    }

    public function writeOff(string $id): ?WriteOff
    {
        $model = TreasuryWriteOffModel::query()->find($id);

        return $model instanceof TreasuryWriteOffModel
            ? new WriteOff($model->id, $model->pending_id, $model->fiscal_year_id, $model->category_id, Money::fromCents($model->amount_cents), $model->reason, $model->created_by)
            : null;
    }

    public function addWriteOff(WriteOff $writeOff): void
    {
        (new TreasuryWriteOffModel)->forceFill(['id' => $writeOff->id])->fill([
            'pending_id' => $writeOff->pendingId,
            'fiscal_year_id' => $writeOff->fiscalYearId,
            'category_id' => $writeOff->categoryId,
            'amount_cents' => $writeOff->amount->cents,
            'reason' => $writeOff->reason,
            'created_by' => $writeOff->createdBy,
        ])->save();
    }

    public function deleteWriteOff(string $id): void
    {
        TreasuryWriteOffModel::query()->whereKey($id)->delete();
    }

    private function toEntity(?TreasuryPendingModel $model): ?PendingItem
    {
        return $model instanceof TreasuryPendingModel ? new PendingItem(
            new Pending($model->id, PendingDirection::from($model->direction), $model->concept, Money::fromCents($model->amount_cents)),
            $model->fiscal_year_id,
            PendingOrigin::from($model->origin),
            $model->category_id,
            $model->activity_id,
            $model->grant_id,
        ) : null;
    }
}
