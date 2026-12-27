<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * What the opening had to be paid because money of a grant was left, by the end of a year. Nobody says
 * whose it is until an entry that gives money of a grant back settles it: from then on it is of that
 * one. Settled for several grants, nobody knows what part of the rest is of each. In cents, by grant.
 */
final readonly class OpeningOfGrantsToPay
{
    /**
     * @param  array<string, int>  $left  what is still pending then
     * @param  array<string, int>  $settledInYear  what giving money back settled in the year; below zero when more was undone
     */
    private function __construct(
        public array $left,
        public array $settledInYear,
    ) {}

    public static function until(FiscalYear $year): self
    {
        $byThen = TreasuryFiscalYearModel::query()->where('position', '<=', $year->position)->pluck('id')->all();
        // With what undoes each: it settles what it gave back less what was undone of it
        $entries = TreasuryEntryModel::query()->toBase()->from('treasury_entries as entries')
            ->join('treasury_entries as originals', static fn (JoinClause $join): JoinClause => $join->on('originals.id', '=', DB::raw('coalesce(entries.reverses_entry_id, entries.id)')))
            ->join('treasury_pendings as pendings', 'pendings.id', '=', 'originals.settles_pending_id')
            ->join('treasury_grant_shares as shares', 'shares.entry_id', '=', 'originals.id')
            ->where('pendings.origin', PendingOrigin::Opening->value)
            ->where('pendings.direction', PendingDirection::Payable->value)
            ->where('shares.kind', GrantShareKind::Repaid->value)
            ->whereIn('entries.fiscal_year_id', $byThen)
            ->groupBy('pendings.id', 'shares.grant_id')
            ->select('pendings.id', 'shares.grant_id')
            ->selectRaw('sum(case when entries.fiscal_year_id = ? then -entries.settled_cents else 0 end) as in_year', [$year->id])
            ->get();
        [$left, $settledInYear] = [[], []];

        foreach ($entries as $row) {
            $settledInYear[(string) $row->grant_id] = ($settledInYear[(string) $row->grant_id] ?? 0) + (int) $row->in_year;
        }

        $pendings = TreasuryPendingModel::query()
            ->whereKey($entries->pluck('id')->unique()->all())
            ->withSum(['entries as settled_by_then' => static fn (Builder $entries): Builder => $entries->whereIn('fiscal_year_id', $byThen)], 'settled_cents')
            ->withSum(['writeOffs as given_up_by_then' => static fn (Builder $writeOffs): Builder => $writeOffs->whereIn('fiscal_year_id', $byThen)], 'amount_cents')
            ->get();

        foreach ($pendings as $pending) {
            $of = $entries->where('id', $pending->id);

            if ($of->count() === 1) {
                $grantId = (string) $of->firstOrFail()->grant_id;
                $left[$grantId] = ($left[$grantId] ?? 0) + $pending->amount_cents - abs(self::cents($pending->getAttribute('settled_by_then'))) - self::cents($pending->getAttribute('given_up_by_then'));
            }
        }

        return new self($left, $settledInYear);
    }

    private static function cents(mixed $sum): int
    {
        return is_numeric($sum) ? (int) $sum : 0;
    }
}
