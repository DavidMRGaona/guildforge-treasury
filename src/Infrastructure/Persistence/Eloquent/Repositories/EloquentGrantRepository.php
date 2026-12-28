<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

final readonly class EloquentGrantRepository implements GrantRepositoryInterface
{
    public function find(string $id): ?Grant
    {
        $model = TreasuryGrantModel::query()->find($id);

        return $model instanceof TreasuryGrantModel ? $this->grant($model) : null;
    }

    public function awarded(): array
    {
        return array_values(TreasuryGrantModel::query()
            ->with('openingPendings')
            ->whereIn('status', GrantStatus::awarded())
            ->orderBy('granted_on')
            ->orderBy('id')
            ->get()
            ->map($this->grant(...))
            ->all());
    }

    public function withBefore(): array
    {
        return array_values(TreasuryGrantModel::query()
            ->with('openingPendings')
            ->where(static fn (Builder $query): Builder => $query->withBefore()->orWhereHas('openingPendings'))
            ->orderBy('id')
            ->get()
            ->map($this->grant(...))
            ->all());
    }

    public function names(): array
    {
        $names = [];
        foreach (TreasuryGrantModel::query()->get(['id', 'granter', 'reference']) as $grant) {
            $names[$grant->id] = $grant->label();
        }

        return $names;
    }

    public function save(Grant $grant): void
    {
        $model = TreasuryGrantModel::query()->find($grant->id) ?? (new TreasuryGrantModel)->forceFill(['id' => $grant->id]);
        $model->fill([
            'granter' => $grant->granter,
            'reference' => $grant->reference,
            'purpose' => $grant->purpose,
            'activity_id' => $grant->activityId,
            'status' => $grant->status->value,
            'requested_cents' => $grant->requested?->cents,
            'granted_cents' => $grant->granted?->cents,
            'granted_on' => $grant->grantedOn?->format('Y-m-d'),
            'runs_from' => $grant->runsFrom?->format('Y-m-d'),
            'runs_until' => $grant->runsUntil?->format('Y-m-d'),
            'justify_by' => $grant->justifyBy?->format('Y-m-d'),
            'report' => $grant->report,
            'notes' => $grant->notes,
            'received_before_cents' => $grant->before->received?->cents,
            'spent_before_cents' => $grant->before->spent?->cents,
        ])->save();
        $model->openingPendings()->whereKeyNot($grant->before->pendingIds)->update(['grant_id' => null]);
        TreasuryPendingModel::query()->where('origin', PendingOrigin::Opening->value)->whereKey($grant->before->pendingIds)->update(['grant_id' => $grant->id]);
    }

    public function delete(string $id): void
    {
        TreasuryGrantModel::query()->whereKey($id)->delete();
    }

    public function anyOfActivity(string $activityId): bool
    {
        return TreasuryGrantModel::query()->where('activity_id', $activityId)->exists();
    }

    public function anyOpenOfActivity(string $activityId): bool
    {
        return TreasuryGrantModel::query()->where('activity_id', $activityId)->whereNotIn('status', GrantStatus::over())->exists();
    }

    public function hasShares(string $id): bool
    {
        return TreasuryGrantShareModel::query()->where('grant_id', $id)->exists();
    }

    public function countsInApprovedYear(string $id): bool
    {
        $approved = static fn (Builder $years): Builder => $years->where('status', FiscalYearStatus::Approved->value);

        return TreasuryGrantShareModel::query()->where('grant_id', $id)->whereHas('entry.fiscalYear', $approved)->exists()
            || TreasuryPendingModel::query()->where('grant_id', $id)->whereHas('fiscalYear', $approved)->exists()
            || (TreasuryGrantModel::query()->whereKey($id)->withBefore()->exists() && $approved(TreasuryFiscalYearModel::query())->exists());
    }

    private function grant(TreasuryGrantModel $model): Grant
    {
        return new Grant(
            id: $model->id,
            granter: $model->granter,
            reference: $model->reference,
            activityId: $model->activity_id,
            status: GrantStatus::from($model->status),
            purpose: $model->purpose,
            requested: $this->money($model->requested_cents),
            granted: $this->money($model->granted_cents),
            grantedOn: $this->day($model->granted_on),
            runsFrom: $this->day($model->runs_from),
            runsUntil: $this->day($model->runs_until),
            justifyBy: $this->day($model->justify_by),
            report: $model->report,
            notes: $model->notes,
            before: new GrantBefore(
                $this->money($model->received_before_cents),
                $this->money($model->spent_before_cents),
                array_values($model->openingPendings->map(static fn (TreasuryPendingModel $pending): string => $pending->id)->all()),
            ),
        );
    }

    private function money(?int $cents): ?Money
    {
        return $cents === null ? null : Money::fromCents($cents);
    }

    private function day(?Carbon $day): ?DateTimeImmutable
    {
        return $day instanceof Carbon ? new DateTimeImmutable($day->format('Y-m-d')) : null;
    }
}
