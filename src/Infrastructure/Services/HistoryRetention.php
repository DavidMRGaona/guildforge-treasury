<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\Services\HistoryRetentionInterface;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

final readonly class HistoryRetention implements HistoryRetentionInterface
{
    public const int BATCH = 500;

    public function __construct(
        private RetentionPolicyInterface $retention,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function forgetOld(): int
    {
        try {
            $period = $this->retention->period(RetentionPeriodKey::InternalLogs);
        } catch (RetentionPolicyUnavailableException) {
            // Already warned about by the reader, once a day
            return 0;
        }

        $approved = $this->lastApproval();

        if (! $period instanceof RetentionPeriod || ! $approved instanceof DateTimeImmutable) {
            return 0;
        }

        $forgotten = $this->deleteBefore(min($period->before(now()->toImmutable()), $approved));

        if ($forgotten > 0) {
            Log::info('Old changes of the treasury history deleted', ['changes' => $forgotten]);
        }

        return $forgotten;
    }

    private function lastApproval(): ?DateTimeImmutable
    {
        return TreasuryAnnualAccountsModel::query()
            ->whereIn('fiscal_year_id', TreasuryFiscalYearModel::query()->where('status', FiscalYearStatus::Approved->value)->select('id'))
            ->whereNotNull('approved_at')
            ->latest('approved_at')
            ->first(['id', 'approved_at'])
            ?->approved_at
            ?->toImmutable();
    }

    private function deleteBefore(DateTimeImmutable $before): int
    {
        $deleted = 0;

        do {
            $ids = TreasuryChangeModel::query()
                ->where('created_at', '<', $this->timezone->toStorage($before))
                ->oldest()
                ->orderBy('id')
                ->limit(self::BATCH)
                ->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : TreasuryChangeModel::query()->whereKey($ids->all())->delete();
        } while ($ids->count() === self::BATCH);

        return $deleted;
    }
}
