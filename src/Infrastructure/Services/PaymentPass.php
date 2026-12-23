<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\Enums\PaymentReadOutcome;
use App\Application\Payments\Services\PaymentReaderInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\PassStepDTO;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\PassPhase;
use Modules\Treasury\Domain\Enums\PaymentState;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Throwable;

/**
 * A pass over a source, step by step: first what waits or was announced and not dealt with; then
 * everything it holds since the first fiscal year, compared with what the ledger follows; last, what
 * the ledger follows and it did not return. It only finds what to look at: PaymentFollowerInterface
 * asks for each one again, since what a page says may be old by then.
 */
final readonly class PaymentPass
{
    public const int PER_STEP = 100;

    /** A source whose pages go round never ends: 100.000 payments */
    public const int MAX_PAGES = 1_000;

    private const int REJECTED_IDS_KEPT = 50;

    public function __construct(
        private PaymentReaderInterface $reader,
        private PaymentFollowerInterface $follower,
        private FiscalYearRepositoryInterface $years,
        private TreasuryWriteLock $lock,
    ) {}

    /**
     * @return PassStepDTO|null the next one; null when it is over, or another took its place
     */
    public function run(string $type, int $startedAt, PassStepDTO $step): ?PassStepDTO
    {
        $source = TreasuryPaymentSourceModel::query()->find($type);

        if (! $source instanceof TreasuryPaymentSourceModel || ! $source->is_passing || $source->pass_started_at?->getTimestamp() !== $startedAt) {
            return null;
        }

        // Says it goes on
        $source->touch();

        return match ($step->phase) {
            PassPhase::Pending => $this->pending($source, $step),
            PassPhase::History => $this->history($source, $step),
            PassPhase::Unseen => $this->unseen($source, $step),
        };
    }

    private function pending(TreasuryPaymentSourceModel $source, PassStepDTO $step): PassStepDTO
    {
        $of = static fn (string $table): QueryBuilder => DB::table($table)
            ->select('source_id')
            ->where('source_type', $source->type)
            ->when($step->cursor !== null, static fn (QueryBuilder $query): QueryBuilder => $query->where('source_id', '>', $step->cursor));
        // Put in order by the database alone, which is who reads the cursor: PHP may see another order
        $ids = array_values(array_map(strval(...), $of('treasury_payments')
            ->where('state', PaymentState::Waiting->value)
            ->union($of('treasury_payment_notices'))
            ->orderBy('source_id')
            ->limit(self::PER_STEP)
            ->pluck('source_id')
            ->all()));
        $hasFailed = $this->settle($source, $ids) || $step->hasFailed;

        return count($ids) < self::PER_STEP
            ? new PassStepDTO(PassPhase::History, hasFailed: $hasFailed)
            : new PassStepDTO(PassPhase::Pending, array_last($ids), hasFailed: $hasFailed);
    }

    private function history(TreasuryPaymentSourceModel $source, PassStepDTO $step): ?PassStepDTO
    {
        $first = $this->years->first();

        if (! $first instanceof FiscalYear) {
            return $this->end($source, $step->hasFailed ? PaymentReadOutcome::Failed : PaymentReadOutcome::Read);
        }

        if ($step->pages >= self::MAX_PAGES) {
            return $this->end($source, PaymentReadOutcome::Failed);
        }

        $page = $this->reader->history($source->type, $first->startsOn->format('Y-m-d'), $step->cursor, self::PER_STEP);

        if (! $page->isRead()) {
            // Nothing is known of the rest, so nothing is taken for gone
            return $this->end($source, $page->outcome);
        }

        $hasFailed = $this->settle($source, $this->different($source, $page->payments)) || $step->hasFailed;
        $this->markSeen($source, [...array_map(static fn (PaymentDTO $payment): string => $payment->id, $page->payments), ...$page->rejectedIds]);
        // Counted along the steps and not in the row, so a step done twice counts once
        $rejectedIds = array_slice([...$step->rejectedIds, ...$page->rejectedIds], 0, self::REJECTED_IDS_KEPT);
        $rejectedCount = $step->rejectedCount + $page->rejectedCount;
        $source->fill(['rejected_ids' => $rejectedIds, 'rejected_count' => $rejectedCount])->save();

        return $page->isLast()
            ? new PassStepDTO(PassPhase::Unseen, hasFailed: $hasFailed)
            : new PassStepDTO(PassPhase::History, $page->nextCursor, $step->pages + 1, $hasFailed, $rejectedIds, $rejectedCount);
    }

    /**
     * Many at once: never while somebody deletes a year, which changes them one by one, and always in
     * the same order, so two passes never wait for each other
     *
     * @param  list<string>  $ids
     */
    private function markSeen(TreasuryPaymentSourceModel $source, array $ids): void
    {
        DB::transaction(function () use ($source, $ids): void {
            $this->lock->share();
            $keys = TreasuryPaymentModel::query()
                ->where('source_type', $source->type)
                ->whereIn('source_id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');
            TreasuryPaymentModel::query()->whereKey($keys)->toBase()->update(['seen_at' => $source->pass_started_at]);
        });
    }

    private function unseen(TreasuryPaymentSourceModel $source, PassStepDTO $step): ?PassStepDTO
    {
        // Those somebody has to look at, or has looked at, are known already
        $ids = array_values(array_map(strval(...), TreasuryPaymentModel::query()
            ->where('source_type', $source->type)
            ->where('state', PaymentState::Entered->value)
            ->whereNull('unavailable_since')
            ->whereNull('kept_at')
            ->where(static fn (Builder $query): Builder => $query->whereNull('seen_at')->orWhere('seen_at', '<', $source->pass_started_at))
            ->when($step->cursor !== null, static fn (Builder $query): Builder => $query->where('source_id', '>', $step->cursor))
            ->orderBy('source_id')
            ->limit(self::PER_STEP)
            ->pluck('source_id')
            ->all()));
        $hasFailed = $this->settle($source, $ids) || $step->hasFailed;

        return count($ids) < self::PER_STEP
            ? $this->end($source, $hasFailed ? PaymentReadOutcome::Failed : PaymentReadOutcome::Read)
            : new PassStepDTO(PassPhase::Unseen, array_last($ids), hasFailed: $hasFailed);
    }

    /**
     * Those the ledger does not follow, or not as they are now. What waits has just been tried.
     *
     * @param  list<PaymentDTO>  $payments
     * @return list<string>
     */
    private function different(TreasuryPaymentSourceModel $source, array $payments): array
    {
        $kept = TreasuryPaymentModel::query()
            ->where('source_type', $source->type)
            ->whereIn('source_id', array_map(static fn (PaymentDTO $payment): string => $payment->id, $payments))
            ->get()
            ->keyBy('source_id');

        $different = array_filter($payments, static function (PaymentDTO $payment) use ($kept): bool {
            $of = $kept->get($payment->id);

            return ! $of instanceof TreasuryPaymentModel || ($of->state !== PaymentState::Waiting->value && (
                $of->state !== PaymentState::Entered->value
                || $of->unavailable_since !== null
                || $of->kept_at !== null
                || $of->amount_cents !== $payment->amountCents
                || $of->paid_on?->format('Y-m-d') !== $payment->paidOn
                || $of->method !== $payment->method->value
                || $of->concept !== $payment->concept
            ));
        });

        return array_values(array_map(static fn (PaymentDTO $payment): string => $payment->id, $different));
    }

    /**
     * One that cannot be looked at never keeps the others from it
     *
     * @param  list<string>  $ids
     * @return bool whether any could not
     */
    private function settle(TreasuryPaymentSourceModel $source, array $ids): bool
    {
        $hasFailed = false;

        foreach ($ids as $id) {
            try {
                $hasFailed = ! $this->follower->settle($source->type, $id) || $hasFailed;
            } catch (Throwable $exception) {
                report($exception);
                $hasFailed = true;
            }
        }

        return $hasFailed;
    }

    private function end(TreasuryPaymentSourceModel $source, PaymentReadOutcome $outcome): null
    {
        $source->fill(['is_passing' => false, 'pass_ended_at' => now(), 'pass_outcome' => $outcome->value])->save();

        return null;
    }
}
