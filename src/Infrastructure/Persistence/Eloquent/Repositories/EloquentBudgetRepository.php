<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\BudgetStatus;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetLine;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;

final readonly class EloquentBudgetRepository implements BudgetRepositoryInterface
{
    public function of(BudgetOwner $owner): array
    {
        return array_values($this->versions($owner)->get()->map($this->toEntity(...))->all());
    }

    public function draftOf(BudgetOwner $owner): ?Budget
    {
        return $this->newest($this->versions($owner)->where('status', BudgetStatus::Draft->value));
    }

    public function currentOf(BudgetOwner $owner): ?Budget
    {
        return $this->newest($this->versions($owner)->where('status', '!=', BudgetStatus::Draft->value));
    }

    public function anyOf(BudgetOwner $owner): bool
    {
        return $this->versions($owner)->exists();
    }

    public function anyWithCategory(string $categoryId): bool
    {
        return TreasuryBudgetLineModel::query()->where('category_id', $categoryId)->exists();
    }

    public function save(Budget $budget, ?string $decidedBy = null): void
    {
        $model = TreasuryBudgetModel::query()->find($budget->id) ?? (new TreasuryBudgetModel)->forceFill(['id' => $budget->id]);
        $model->fill([
            'fiscal_year_id' => $budget->owner->fiscalYearId,
            'activity_id' => $budget->owner->activityId,
            'version' => $budget->version,
            'status' => $budget->status->value,
            'assembly_on' => $budget->assemblyOn?->format('Y-m-d'),
            'minutes' => $budget->minutes,
            'decided_by' => $decidedBy,
            'decided_at' => $budget->isDraft() ? null : Carbon::now(),
        ])->save();
        $model->lines()->delete();

        foreach ($budget->lines as $line) {
            $model->lines()->create([
                'category_id' => $line->categoryId,
                'category_name' => $line->categoryName,
                'amount_cents' => $line->amount->cents,
            ]);
        }
    }

    public function delete(string $id): void
    {
        TreasuryBudgetLineModel::query()->where('budget_id', $id)->delete();
        TreasuryBudgetModel::query()->whereKey($id)->delete();
    }

    /**
     * @return Builder<TreasuryBudgetModel>
     */
    private function versions(BudgetOwner $owner): Builder
    {
        return TreasuryBudgetModel::query()
            ->with('lines')
            ->where($owner->fiscalYearId === null ? 'activity_id' : 'fiscal_year_id', $owner->id())
            ->orderByDesc('version');
    }

    /**
     * @param  Builder<TreasuryBudgetModel>  $versions
     */
    private function newest(Builder $versions): ?Budget
    {
        $model = $versions->first();

        return $model instanceof TreasuryBudgetModel ? $this->toEntity($model) : null;
    }

    private function toEntity(TreasuryBudgetModel $model): Budget
    {
        return new Budget(
            id: $model->id,
            owner: $model->fiscal_year_id === null ? BudgetOwner::activity((string) $model->activity_id) : BudgetOwner::fiscalYear($model->fiscal_year_id),
            version: $model->version,
            status: BudgetStatus::from($model->status),
            lines: array_values($model->lines->map(static fn (TreasuryBudgetLineModel $line): BudgetLine => new BudgetLine($line->category_id, Money::fromCents($line->amount_cents), $line->category_name))->all()),
            assemblyOn: $model->assembly_on === null ? null : new DateTimeImmutable($model->assembly_on->format('Y-m-d')),
            minutes: $model->minutes,
        );
    }
}
