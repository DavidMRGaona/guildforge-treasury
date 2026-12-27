<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentNotice;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Domain\Entities\SourcePayment;
use Modules\Treasury\Domain\Enums\PaymentState;
use Modules\Treasury\Domain\Enums\WaitReason;
use Modules\Treasury\Domain\Repositories\SourcePaymentRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\PaymentTerms;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentNoticeModel;

final readonly class EloquentSourcePaymentRepository implements SourcePaymentRepositoryInterface
{
    public function find(string $id): ?SourcePayment
    {
        $model = TreasuryPaymentModel::query()->find($id);

        return $model instanceof TreasuryPaymentModel ? $this->toEntity($model) : null;
    }

    public function lock(string $sourceType, string $sourceId): SourcePayment
    {
        // Two that arrive at once with a payment nobody has: the second waits here for the first
        DB::table('treasury_payments')->insertOrIgnore([
            'id' => Str::uuid7()->toString(),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'state' => PaymentState::Unread->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->toEntity(TreasuryPaymentModel::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->lockForUpdate()
            ->sole());
    }

    public function save(SourcePayment $payment): void
    {
        TreasuryPaymentModel::query()->findOrFail($payment->id)->fill([
            'state' => $payment->state->value,
            'waits_for' => $payment->waitsFor?->value,
            'amount_cents' => $payment->terms?->amount->cents,
            'paid_on' => $payment->terms?->paidOn->format('Y-m-d'),
            'method' => $payment->terms?->method->value,
            'concept' => $payment->terms?->concept,
            'account_id' => $payment->accountId,
            'unavailable_since' => $payment->unavailableSince,
            'kept_at' => $payment->keptAt,
            'settled_pending_id' => $payment->settledPendingId,
            'settled_whole' => $payment->settledWhole,
            'waiting_cents' => $payment->waitingAmount?->cents,
        ])->save();
    }

    public function forget(string $id): void
    {
        TreasuryPaymentModel::query()->whereKey($id)->delete();
    }

    public function note(string $sourceType, string $sourceId, PaymentNotice $notice): void
    {
        TreasuryPaymentNoticeModel::query()->create(['source_type' => $sourceType, 'source_id' => $sourceId, 'notice' => $notice->value]);
    }

    public function noted(string $sourceType, string $sourceId): array
    {
        return TreasuryPaymentNoticeModel::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->get()
            ->mapWithKeys(static fn (TreasuryPaymentNoticeModel $row): array => [$row->id => PaymentNotice::from($row->notice)])
            ->all();
    }

    public function forgetNotices(array $ids): void
    {
        TreasuryPaymentNoticeModel::query()->whereKey($ids)->delete();
    }

    private function toEntity(TreasuryPaymentModel $model): SourcePayment
    {
        $isRead = $model->amount_cents !== null && $model->paid_on !== null;

        return new SourcePayment(
            id: $model->id,
            sourceType: $model->source_type,
            sourceId: $model->source_id,
            state: PaymentState::from($model->state),
            waitsFor: $model->waits_for === null ? null : WaitReason::from($model->waits_for),
            terms: $isRead ? new PaymentTerms(
                Money::fromCents($model->amount_cents),
                new DateTimeImmutable($model->paid_on->format('Y-m-d')),
                PaymentMethod::tryFrom((string) $model->method) ?? PaymentMethod::Other,
                (string) $model->concept,
            ) : null,
            accountId: $model->account_id,
            unavailableSince: $model->unavailable_since?->toDateTimeImmutable(),
            keptAt: $model->kept_at?->toDateTimeImmutable(),
            settledPendingId: $model->settled_pending_id,
            settledWhole: $model->settled_whole,
            waitingAmount: $model->waiting_cents === null ? null : Money::fromCents($model->waiting_cents),
        );
    }
}
