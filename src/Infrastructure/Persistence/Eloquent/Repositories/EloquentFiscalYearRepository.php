<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

final readonly class EloquentFiscalYearRepository implements FiscalYearRepositoryInterface
{
    public function find(string $id): ?FiscalYear
    {
        return $this->toEntity(TreasuryFiscalYearModel::query()->find($id));
    }

    public function first(): ?FiscalYear
    {
        return $this->toEntity(TreasuryFiscalYearModel::query()->orderBy('position')->first());
    }

    public function last(): ?FiscalYear
    {
        return $this->toEntity(TreasuryFiscalYearModel::query()->orderByDesc('position')->first());
    }

    public function any(): bool
    {
        return TreasuryFiscalYearModel::query()->exists();
    }

    public function all(): array
    {
        return $this->listOf(TreasuryFiscalYearModel::query());
    }

    public function containing(DateTimeImmutable $day): ?FiscalYear
    {
        // By the day alone: SQLite keeps a time beside it
        return $this->toEntity(TreasuryFiscalYearModel::query()
            ->whereDate('starts_on', '<=', $day->format('Y-m-d'))
            ->whereDate('ends_on', '>=', $day->format('Y-m-d'))
            ->first());
    }

    public function oldestOpen(): ?FiscalYear
    {
        return $this->toEntity(TreasuryFiscalYearModel::query()->where('status', FiscalYearStatus::Open->value)->orderBy('position')->first());
    }

    public function open(): array
    {
        return $this->listOf(TreasuryFiscalYearModel::query()->where('status', FiscalYearStatus::Open->value));
    }

    public function anyEarlierNotApproved(int $position): bool
    {
        return TreasuryFiscalYearModel::query()
            ->where('position', '<', $position)
            ->where('status', '!=', FiscalYearStatus::Approved->value)
            ->exists();
    }

    public function add(FiscalYear $year): void
    {
        (new TreasuryFiscalYearModel)->forceFill(['id' => $year->id])->fill([
            'position' => $year->position,
            'label' => $year->label,
            'starts_on' => $year->startsOn->format('Y-m-d'),
            'ends_on' => $year->endsOn->format('Y-m-d'),
            'status' => $year->status->value,
            'opened_by' => $year->openedBy,
        ])->save();
    }

    public function saveStatus(FiscalYear $year): void
    {
        TreasuryFiscalYearModel::query()->findOrFail($year->id)->fill([
            'status' => $year->status->value,
            ...($year->isOutdated ? [] : ['outdated_since' => null]),
        ])->save();
    }

    public function outdate(string $id): void
    {
        TreasuryFiscalYearModel::query()
            ->whereKey($id)
            ->where('status', FiscalYearStatus::Closed->value)
            ->whereNull('outdated_since')
            ->update(['outdated_since' => now()]);
    }

    public function delete(string $id): void
    {
        TreasuryFiscalYearModel::query()->whereKey($id)->delete();
    }

    /**
     * @param  Builder<TreasuryFiscalYearModel>  $query
     * @return list<FiscalYear>
     */
    private function listOf(Builder $query): array
    {
        return array_values(array_filter($query->orderBy('position')->get()->map($this->toEntity(...))->all()));
    }

    private function toEntity(?TreasuryFiscalYearModel $model): ?FiscalYear
    {
        if (! $model instanceof TreasuryFiscalYearModel) {
            return null;
        }

        return FiscalYear::restore(
            id: $model->id,
            position: $model->position,
            startsOn: new DateTimeImmutable($model->starts_on->format('Y-m-d')),
            status: FiscalYearStatus::from($model->status),
            openedBy: $model->opened_by,
            isOutdated: $model->outdated_since !== null,
        );
    }
}
