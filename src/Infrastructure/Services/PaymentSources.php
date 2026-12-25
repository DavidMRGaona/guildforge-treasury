<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Payments\DTOs\PaymentHistoryPageDTO;
use App\Application\Payments\DTOs\PaymentSourceSummaryDTO;
use App\Application\Payments\Enums\PaymentReadOutcome;
use App\Application\Payments\Services\PaymentReaderInterface;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\PaymentPreviewDTO;
use Modules\Treasury\Application\DTOs\PaymentSourceDTO;
use Modules\Treasury\Application\DTOs\PreviewedPaymentsDTO;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\PaymentRefusal;
use Modules\Treasury\Domain\Enums\WaitReason;
use Modules\Treasury\Domain\Exceptions\PaymentRefusedException;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Jobs\PassPaymentsJob;

final readonly class PaymentSources implements PaymentSourcesInterface
{
    /** Pages counted before activating it: 5.000 payments, far more than an association has in a few years */
    private const int PREVIEW_PAGES = 10;

    /** A pass that has said nothing for this long was cut short, and the next one starts again */
    private const int PASS_MINUTES = 30;

    public function __construct(
        private PaymentReaderInterface $reader,
        private PaymentPlacement $placement,
        private FiscalYearRepositoryInterface $years,
        private TreasurySettingsInterface $settings,
        private TreasuryWriteLock $lock,
    ) {}

    public function all(): array
    {
        $followed = TreasuryPaymentSourceModel::query()->orderBy('label')->get()->keyBy('type');
        $sources = [];

        foreach ($this->reader->sources() as $offered) {
            $source = $followed->pull($offered->type);
            $sources[] = $source instanceof TreasuryPaymentSourceModel
                ? $this->followed($source, $offered->label, true)
                : new PaymentSourceDTO($offered->type, $offered->label, true, false);
        }

        foreach ($followed as $source) {
            $sources[] = $this->followed($source, $source->label, false);
        }

        return $sources;
    }

    public function refusal(string $type): ?PaymentRefusal
    {
        return match (true) {
            TreasuryPaymentSourceModel::query()->whereKey($type)->exists() => PaymentRefusal::SourceActive,
            ! $this->offered($type) instanceof PaymentSourceSummaryDTO => PaymentRefusal::SourceUnknown,
            ! $this->years->any() => PaymentRefusal::NotStarted,
            $this->settings->current()->unclassifiedAccountId === null => PaymentRefusal::NoUnclassifiedAccount,
            default => null,
        };
    }

    public function preview(string $type): PaymentPreviewDTO
    {
        $this->refuse($this->refusal($type));
        // Before the first page: what changes while they are read is noticed too
        $fingerprint = $this->placement->fingerprint();
        $since = ($this->years->first() ?? throw PaymentRefusedException::because(PaymentRefusal::NotStarted))->startsOn;
        [$cursor, $count, $cents, $accounts, $waiting, $rejected, $isLast] = [null, 0, 0, [], 0, 0, false];
        [$approved, $closed] = [null, null];

        for ($page = 0; $page < self::PREVIEW_PAGES && ! $isLast; $page++) {
            $read = $this->reader->history($type, $since->format('Y-m-d'), $cursor, PaymentHistoryPageDTO::MAX_LIMIT);
            $this->refuse($read->isRead() ? null : PaymentRefusal::SourceUnreadable);
            $rejected += $read->rejectedCount;

            foreach ($read->payments as $payment) {
                $place = $this->placement->of(PaymentPlacement::termsOf($payment));

                if ($place->isMoved || $place->waitsFor === WaitReason::OpenYear) {
                    $approved = PreviewedPaymentsDTO::adding($approved, $payment->amountCents, $place->year);
                } elseif ($place->year?->status === FiscalYearStatus::Closed) {
                    $closed = PreviewedPaymentsDTO::adding($closed, $payment->amountCents, $place->year);
                }

                if (! $place->year instanceof FiscalYear || $place->accountId === null) {
                    $waiting++;

                    continue;
                }

                $count++;
                $cents += $payment->amountCents;
                $accounts[$place->accountId] = [($accounts[$place->accountId][0] ?? 0) + 1, ($accounts[$place->accountId][1] ?? 0) + $payment->amountCents];
            }

            $cursor = $read->nextCursor;
            $isLast = $read->isLast();
        }

        $years = $this->years->all();

        return new PaymentPreviewDTO(
            $since,
            $count,
            Money::fromCents($cents),
            array_map(static fn (array $of): array => ['count' => $of[0], 'total' => Money::fromCents($of[1])], $accounts),
            $waiting,
            $rejected,
            $isLast,
            $approved,
            $closed,
            array_any($years, static fn (FiscalYear $year): bool => ! $year->isOpen()),
            array_any($years, static fn (FiscalYear $year): bool => $year->status === FiscalYearStatus::Approved),
            $fingerprint,
        );
    }

    public function activate(string $type, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($type, $read, $actorId): void {
            $this->lock->acquire();
            $this->refuse($this->refusal($type) ?? (hash_equals($this->placement->fingerprint(), $read) ? null : PaymentRefusal::PreviewChanged));
            TreasuryPaymentSourceModel::query()->create([
                'type' => $type,
                'label' => $this->offered($type)->label ?? $type,
                'activated_by' => $actorId,
            ]);
            $this->pass($type);
        });
    }

    public function passAll(): void
    {
        foreach (TreasuryPaymentSourceModel::query()->pluck('type') as $type) {
            $this->pass((string) $type);
        }
    }

    /**
     * One that starts while another is under way takes its place: the first one stops at its next step
     */
    private function pass(string $type): void
    {
        $started = now()->startOfSecond();
        TreasuryPaymentSourceModel::query()->findOrFail($type)->fill(['is_passing' => true, 'pass_started_at' => $started])->save();
        PassPaymentsJob::dispatch($type, $started->getTimestamp())->afterCommit();
    }

    private function followed(TreasuryPaymentSourceModel $source, string $label, bool $isOffered): PaymentSourceDTO
    {
        $isPassing = $source->is_passing && $source->updated_at?->isAfter(now()->subMinutes(self::PASS_MINUTES)) === true;
        $wasCut = $source->is_passing && ! $isPassing;

        return new PaymentSourceDTO(
            type: $source->type,
            label: $label,
            isOffered: $isOffered,
            isActive: true,
            isPassing: $isPassing,
            passedAt: $source->pass_ended_at?->toDateTimeImmutable(),
            outcome: $wasCut ? PaymentReadOutcome::Failed : PaymentReadOutcome::tryFrom((string) $source->pass_outcome),
            rejectedIds: $source->rejected_ids ?? [],
            rejectedCount: $source->rejected_count,
        );
    }

    private function offered(string $type): ?PaymentSourceSummaryDTO
    {
        return array_find($this->reader->sources(), static fn (PaymentSourceSummaryDTO $source): bool => $source->type === $type);
    }

    private function refuse(?PaymentRefusal $refusal): void
    {
        if ($refusal instanceof PaymentRefusal) {
            throw PaymentRefusedException::because($refusal);
        }
    }
}
