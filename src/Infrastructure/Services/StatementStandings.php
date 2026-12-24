<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\StatementStandingDTO;
use Modules\Treasury\Application\Services\StatementStandingsInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;

final readonly class StatementStandings implements StatementStandingsInterface
{
    public function __construct(
        private TreasuryBalancesInterface $balances,
        private TimezoneServiceInterface $timezones,
    ) {}

    public function of(string $accountId): ?StatementStandingDTO
    {
        $last = TreasuryStatementImportModel::query()
            ->where('account_id', $accountId)
            ->whereNotNull('closing_cents')
            ->orderByDesc('to_on')
            ->orderByDesc('id')
            ->first();

        if ($last?->closing_cents === null) {
            return null;
        }

        // Calendar days compared as written: today is the display zone's
        $on = new DateTimeImmutable(min($last->to_on->format('Y-m-d'), $this->timezones->today()->format('Y-m-d')));
        $pending = TreasuryStatementLineModel::query()
            ->pending()
            ->where('account_id', $accountId)
            ->whereDate('occurred_on', '<=', $on->format('Y-m-d'))
            ->select('amount_cents')
            ->selectSub(TreasuryStatementLineModel::matchedCents(), 'matched_cents')
            ->get();

        return new StatementStandingDTO(
            accountId: $accountId,
            from: new DateTimeImmutable($last->from_on->format('Y-m-d')),
            on: $on,
            bank: Money::fromCents($last->closing_cents),
            book: $this->balances->accounts($on)[$accountId] ?? Money::zero(),
            pending: $pending->count(),
            pendingSum: Money::fromCents((int) $pending->sum(static fn (TreasuryStatementLineModel $line): int => $line->amount_cents - (int) $line->matched_cents)),
        );
    }

    public function pendingUntil(DateTimeImmutable $day): array
    {
        return array_map(intval(...), TreasuryStatementLineModel::query()
            ->pending()
            ->whereDate('occurred_on', '<=', $day->format('Y-m-d'))
            ->toBase()
            ->groupBy('account_id')
            ->selectRaw('account_id, count(*) as pending')
            ->pluck('pending', 'account_id')
            ->all());
    }
}
