<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Repositories\BalanceCheckRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;

final readonly class EloquentBalanceCheckRepository implements BalanceCheckRepositoryInterface
{
    public function find(string $id): ?BalanceCheck
    {
        $model = TreasuryBalanceCheckModel::query()->find($id);

        return $model instanceof TreasuryBalanceCheckModel ? new BalanceCheck(
            id: $model->id,
            accountId: $model->account_id,
            fiscalYearId: $model->fiscal_year_id,
            checkedOn: new DateTimeImmutable($model->checked_on->format('Y-m-d')),
            real: Money::fromCents($model->real_cents),
            book: Money::fromCents($model->book_cents),
            note: $model->note,
            checkedBy: $model->checked_by,
            checkedAt: $model->created_at === null ? null : DateTimeImmutable::createFromInterface($model->created_at)->setTimezone(new DateTimeZone('UTC')),
        ) : null;
    }

    public function add(BalanceCheck $check): void
    {
        (new TreasuryBalanceCheckModel)->forceFill(['id' => $check->id])->fill([
            'account_id' => $check->accountId,
            'fiscal_year_id' => $check->fiscalYearId,
            'checked_on' => $check->checkedOn->format('Y-m-d'),
            'real_cents' => $check->real->cents,
            'book_cents' => $check->book->cents,
            'note' => $check->note,
            'checked_by' => $check->checkedBy,
        ])->save();
    }

    public function delete(string $id): void
    {
        TreasuryBalanceCheckModel::query()->whereKey($id)->delete();
    }

    public function anyOfAccount(string $accountId): bool
    {
        return TreasuryBalanceCheckModel::query()->where('account_id', $accountId)->exists();
    }

    public function anyInYear(string $fiscalYearId): bool
    {
        return TreasuryBalanceCheckModel::query()->where('fiscal_year_id', $fiscalYearId)->exists();
    }
}
