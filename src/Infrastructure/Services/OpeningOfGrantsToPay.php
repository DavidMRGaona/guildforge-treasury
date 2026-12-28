<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * What became, by the end of a year, of what the opening had to be paid because money of a grant was
 * left without spending. In cents, by grant.
 */
final readonly class OpeningOfGrantsToPay
{
    /**
     * @param  array<string, int>  $left  what is still pending
     * @param  array<string, int>  $repaidInYear  what giving money back settled in the year; below zero when more was undone
     */
    private function __construct(
        public array $left,
        public array $repaidInYear,
    ) {}

    public static function until(FiscalYear $year): self
    {
        $byThen = TreasuryFiscalYearModel::query()->where('position', '<=', $year->position)->pluck('id')->all();
        $left = [];

        $pendings = TreasuryPendingModel::query()
            ->ofOpeningToPay()
            ->whereNotNull('grant_id')
            ->withSum(['entries as settled_by_then' => static fn ($settling) => $settling->whereIn('fiscal_year_id', $byThen)], 'settled_cents')
            ->withSum(['writeOffs as given_up_by_then' => static fn ($writeOffs) => $writeOffs->whereIn('fiscal_year_id', $byThen)], 'amount_cents')
            ->get();

        foreach ($pendings as $pending) {
            $left[(string) $pending->grant_id] = ($left[(string) $pending->grant_id] ?? 0)
                + $pending->amount_cents - abs(self::cents($pending->getAttribute('settled_by_then'))) - self::cents($pending->getAttribute('given_up_by_then'));
        }

        return new self($left, $left === [] ? [] : self::repaidIn($year));
    }

    /**
     * @return array<string, int>
     */
    private static function repaidIn(FiscalYear $year): array
    {
        $cents = [];

        $entries = TreasuryEntryModel::query()->toBase()->from('treasury_entries as entries')
            ->join('treasury_entries as originals', static fn (JoinClause $join): JoinClause => $join->on('originals.id', '=', DB::raw('coalesce(entries.reverses_entry_id, entries.id)')))
            ->join('treasury_grant_shares as shares', 'shares.entry_id', '=', 'originals.id')
            ->whereIn('originals.settles_pending_id', static fn (Builder $pendings): Builder => $pendings
                ->select('id')
                ->from('treasury_pendings')
                ->whereColumn('treasury_pendings.grant_id', 'shares.grant_id'))
            ->where('shares.kind', GrantShareKind::Repaid->value)
            ->where('entries.fiscal_year_id', $year->id)
            ->groupBy('shares.grant_id')
            ->select('shares.grant_id')
            ->selectRaw('sum(-entries.settled_cents) as cents')
            ->get();

        foreach ($entries as $entry) {
            $cents[(string) $entry->grant_id] = self::cents($entry->cents);
        }

        return $cents;
    }

    private static function cents(mixed $sum): int
    {
        return is_numeric($sum) ? (int) $sum : 0;
    }
}
