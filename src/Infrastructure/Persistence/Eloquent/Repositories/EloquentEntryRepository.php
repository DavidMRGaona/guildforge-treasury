<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

final readonly class EloquentEntryRepository implements EntryRepositoryInterface
{
    public function find(string $id): ?Entry
    {
        return $this->toEntity(TreasuryEntryModel::query()->find($id));
    }

    public function lock(string $id): ?Entry
    {
        return $this->toEntity(TreasuryEntryModel::query()->lockForUpdate()->find($id));
    }

    public function save(Entry $entry): void
    {
        $model = TreasuryEntryModel::query()->find($entry->id) ?? (new TreasuryEntryModel)->forceFill(['id' => $entry->id]);
        $model->fill([
            'fiscal_year_id' => $entry->fiscalYearId,
            'kind' => $entry->kind->value,
            'occurred_on' => $entry->occurredOn->format('Y-m-d'),
            'account_id' => $entry->accountId,
            'to_account_id' => $entry->toAccountId,
            'amount_cents' => $entry->amount->cents,
            'effect_cents' => $entry->effect()->cents,
            'category_id' => $entry->categoryId,
            'movement' => $entry->movement?->value,
            'concept' => $entry->concept,
            'counterparty' => $entry->counterparty,
            'notes' => $entry->notes,
            'reverses_entry_id' => $entry->reversesEntryId,
            'created_by' => $entry->createdBy,
            'activity_id' => $entry->activityId,
            'payment_id' => $entry->paymentId,
        ])->save();
    }

    public function delete(string $id): void
    {
        TreasuryEntryModel::query()->whereKey($id)->delete();
    }

    public function reversedOf(string $id, ?string $exceptId = null): Money
    {
        return Money::fromCents((int) TreasuryEntryModel::query()
            ->where('reverses_entry_id', $id)
            ->when($exceptId !== null, static fn ($query) => $query->whereKeyNot($exceptId))
            ->sum('amount_cents'));
    }

    public function lockOfPayment(string $paymentId): ?Entry
    {
        return $this->toEntity(TreasuryEntryModel::query()
            ->where('payment_id', $paymentId)
            ->whereNull('reverses_entry_id')
            ->whereDoesntHave('reversals')
            ->lockForUpdate()
            ->first());
    }

    public function lockAutomaticIn(string $fiscalYearId): array
    {
        return array_values(array_filter($this->automaticIn($fiscalYearId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->map($this->toEntity(...))
            ->all()));
    }

    public function countAutomaticIn(string $fiscalYearId): int
    {
        return $this->automaticIn($fiscalYearId)->count();
    }

    public function anyWrittenIn(string $fiscalYearId): bool
    {
        return TreasuryEntryModel::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where(static fn (Builder $query): Builder => $query->whereNull('payment_id')->orWhereNotNull('reverses_entry_id'))
            ->exists();
    }

    public function anyInAccount(string $accountId): bool
    {
        return TreasuryEntryModel::query()->where('account_id', $accountId)->orWhere('to_account_id', $accountId)->exists();
    }

    public function anyInCategory(string $categoryId): bool
    {
        return TreasuryEntryModel::query()->where('category_id', $categoryId)->exists();
    }

    public function anyInActivity(string $activityId): bool
    {
        return TreasuryEntryModel::query()->where('activity_id', $activityId)->exists();
    }

    /**
     * @return Builder<TreasuryEntryModel>
     */
    private function automaticIn(string $fiscalYearId): Builder
    {
        return TreasuryEntryModel::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->whereNotNull('payment_id')
            ->whereNull('reverses_entry_id');
    }

    private function toEntity(?TreasuryEntryModel $model): ?Entry
    {
        if (! $model instanceof TreasuryEntryModel) {
            return null;
        }

        return new Entry(
            id: $model->id,
            fiscalYearId: $model->fiscal_year_id,
            kind: EntryKind::from($model->kind),
            occurredOn: new DateTimeImmutable($model->occurred_on->format('Y-m-d')),
            accountId: $model->account_id,
            amount: Money::fromCents($model->amount_cents),
            concept: $model->concept,
            toAccountId: $model->to_account_id,
            categoryId: $model->category_id,
            movement: $model->movement === null ? null : EquityMovement::from($model->movement),
            counterparty: $model->counterparty,
            notes: $model->notes,
            reversesEntryId: $model->reverses_entry_id,
            createdBy: $model->created_by,
            activityId: $model->activity_id,
            paymentId: $model->payment_id,
        );
    }
}
