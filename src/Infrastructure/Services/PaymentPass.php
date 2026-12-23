<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\Enums\PaymentReadOutcome;
use App\Application\Payments\Services\PaymentReaderInterface;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Application\DTOs\PassStepDTO;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\PassPhase;
use Modules\Treasury\Domain\Enums\PaymentState;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentNoticeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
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
    private const int MAX_PAGES = 1_000;

    private const int REJECTED_IDS_KEPT = 50;

    public function __construct(
        private PaymentReaderInterface $reader,
        private PaymentFollowerInterface $follower,
        private FiscalYearRepositoryInterface $years,
    ) {}

    /**
     * @return PassStepDTO|null the next one; null when it is over, or another pass took its place
     */
    public function run(string $type, int $startedAt, PassStepDTO $step): ?PassStepDTO
    {
        $source = TreasuryPaymentSourceModel::query()->find($type);

        if (! $source instanceof TreasuryPaymentSourceModel || $source->pass_started_at?->getTimestamp() !== $startedAt) {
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
        $after = static fn (Builder $query): Builder => $query
            ->where('source_type', $source->type)
            ->when($step->cursor !== null, static fn (Builder $query): Builder => $query->where('source_id', '>', $step->cursor))
            ->orderBy('source_id')
            ->limit(self::PER_STEP);

        // The first ones of both, so what is left out comes after the cursor
        $ids = [
            ...$after(TreasuryPaymentModel::query()->where('state', PaymentState::Waiting->value))->pluck('source_id')->all(),
            ...$after(TreasuryPaymentNoticeModel::query()->select('source_id')->distinct())->pluck('source_id')->all(),
        ];
        $ids = array_map(strval(...), array_unique($ids));
        sort($ids, SORT_STRING);
        $ids = array_slice($ids, 0, self::PER_STEP);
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

        $page = $this->reader->history($source->type, $first->startsOn->format('Y-m-d'), $step->cursor, self::PER_STEP);

        if (! $page->isRead() || $step->pages >= self::MAX_PAGES) {
            // Nothing is known of the rest, so nothing is taken for gone
            return $this->end($source, $page->isRead() ? PaymentReadOutcome::Failed : $page->outcome);
        }

        $hasFailed = $this->settle($source, $this->different($source, $page->payments)) || $step->hasFailed;
        TreasuryPaymentModel::query()
            ->where('source_type', $source->type)
            ->whereIn('source_id', [...array_map(static fn (PaymentDTO $payment): string => $payment->id, $page->payments), ...$page->rejectedIds])
            ->toBase()
            ->update(['seen_at' => $source->pass_started_at]);
        $source->fill([
            'rejected_ids' => array_slice([...($step->pages === 0 ? [] : $source->rejected_ids ?? []), ...$page->rejectedIds], 0, self::REJECTED_IDS_KEPT),
            'rejected_count' => ($step->pages === 0 ? 0 : $source->rejected_count) + $page->rejectedCount,
        ])->save();

        return $page->isLast()
            ? new PassStepDTO(PassPhase::Unseen, hasFailed: $hasFailed)
            : new PassStepDTO(PassPhase::History, $page->nextCursor, $step->pages + 1, $hasFailed);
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
        $source->fill(['pass_ended_at' => now(), 'pass_outcome' => $outcome->value])->save();

        return null;
    }
}
