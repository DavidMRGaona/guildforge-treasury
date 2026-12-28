<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\ValueObjects\Accounts\OpeningGivenBack;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * What the opening had to be paid because money of a grant was left. Nobody says whose it is, and it may
 * be of several things: what is known is what the entries of each grant settle of it, and what was left
 * of the grant when the first year opened.
 *
 * @phpstan-type Settling object{id: string, original: string, pending: string, grant: string, kind: string, year: string, settled: int, shared: int}&\stdClass
 */
final readonly class OpeningOfGrantsToPay
{
    /**
     * @param  array<string, int>  $again  what is still pending by the end of the year of those that give it back; in cents, by grant
     * @param  array<string, int>  $settledInYear  what giving money back settled in the year; below zero when more was undone
     */
    private function __construct(
        public array $again,
        public array $settledInYear,
    ) {}

    public static function until(FiscalYear $year): self
    {
        $byThen = TreasuryFiscalYearModel::query()->where('position', '<=', $year->position)->pluck('id')->all();
        $entries = self::entries()->whereIn('year', $byThen);
        // Only giving money back says that what is pending was left of the grant: what it pays for may be a bill
        $givers = $entries->where('kind', GrantShareKind::Repaid->value);
        [$chosen, $settledInYear, $pendingBy, $left] = [[], [], [], []];

        foreach ($givers as $entry) {
            $chosen[$entry->pending] = array_values(array_unique([...$chosen[$entry->pending] ?? [], $entry->grant]));

            if ($entry->year === $year->id) {
                $settledInYear[$entry->grant] = ($settledInYear[$entry->grant] ?? 0) + $entry->settled;
            }
        }

        if ($chosen === []) {
            return new self([], []);
        }

        $pendings = TreasuryPendingModel::query()
            ->whereKey(array_keys($chosen))
            ->withSum(['entries as settled_by_then' => static fn ($settling) => $settling->whereIn('fiscal_year_id', $byThen)], 'settled_cents')
            ->withSum(['writeOffs as given_up_by_then' => static fn ($writeOffs) => $writeOffs->whereIn('fiscal_year_id', $byThen)], 'amount_cents')
            ->get();

        foreach ($pendings as $pending) {
            $pendingBy[$pending->id] = $pending->amount_cents - abs(self::cents($pending->getAttribute('settled_by_then'))) - self::cents($pending->getAttribute('given_up_by_then'));
        }

        foreach (self::leftAtTheOpening(array_values(array_unique(array_merge(...array_values($chosen)))), $year) as $grantId => $cents) {
            $left[$grantId] = $cents - self::settledBy($entries->where('grant', $grantId));
        }

        return new self(OpeningGivenBack::stillPendingOf($left, $pendingBy, $chosen), $settledInYear);
    }

    /**
     * What may still be settled of it by giving back money of a grant: what was left of it when the first
     * year opened, as its page says, less what its entries settle already. The rest was never there.
     *
     * @param  FiscalYear  $last  the last one there is
     * @param  string|null  $exceptEntryId  an entry that does not count against itself
     */
    public static function leftOf(string $grantId, FiscalYear $last, ?string $exceptEntryId): Money
    {
        return Money::fromCents(max(0, self::leftAtTheOpening([$grantId], $last)[$grantId] - self::settledBy(self::entries($grantId)->where('original', '!==', $exceptEntryId))));
    }

    /**
     * Whether undoing less of an entry, or nothing any more, settles for a grant that gave money back more
     * than leftOf() let it: what it gave back since took what was undone.
     *
     * @param  FiscalYear  $last  the last one there is
     * @param  Money  $settled  what the reversal leaves pending now
     * @param  Money  $shared  what it undoes of the grant now
     */
    public static function takesFromOthers(string $grantId, FiscalYear $last, string $reversalId, Money $settled, Money $shared): bool
    {
        $entries = self::entries($grantId);
        $undone = $entries->firstWhere('id', $reversalId);

        if ($undone === null) {
            return false;
        }

        $after = $entries->reject(static fn (object $entry): bool => $entry->id === $reversalId)
            ->push((object) [
                'id' => $undone->id, 'original' => $undone->original, 'pending' => $undone->pending, 'grant' => $undone->grant, 'kind' => $undone->kind,
                'year' => $undone->year, 'settled' => -$settled->cents, 'shared' => -$shared->cents,
            ]);
        $settledAfter = self::settledBy($after);

        return $settledAfter > self::settledBy($entries)
            && $settledAfter > self::leftAtTheOpening([$grantId], $last)[$grantId]
            // What only pays has no such limit: it may be a bill that the opening had
            && self::settledBy($after->where('kind', GrantShareKind::Repaid->value)) > 0;
    }

    /**
     * What had come in of each grant and was not spent when the first year opened, as its page says; below
     * zero when more was spent
     *
     * @param  list<string>  $grantIds
     * @param  FiscalYear  $year  until when what it had to collect may have been lost
     * @return array<string, int> in cents, by grant
     */
    private static function leftAtTheOpening(array $grantIds, FiscalYear $year): array
    {
        $grants = TreasuryGrantModel::query()->findMany($grantIds)->keyBy('id');
        $opening = OpeningOfGrants::until($year);
        $left = [];

        foreach ($grantIds as $grantId) {
            $grant = $grants->get($grantId);
            $left[$grantId] = (int) $grant?->received_before_cents + ($opening->toCollect[$grantId] ?? 0) - ($opening->lost[$grantId] ?? 0) - (int) $grant?->spent_before_cents;
        }

        return $left;
    }

    /**
     * What entries of one grant settle in all, whatever they settle, with what undoes them. Each settles for
     * the grant no more than what is shared to it.
     *
     * @param  Collection<int, Settling>  $entries
     */
    private static function settledBy(Collection $entries): int
    {
        $settled = 0;

        foreach ($entries->groupBy('original') as $ofOne) {
            $settled += (int) min($ofOne->sum('settled'), $ofOne->sum('shared'));
        }

        return $settled;
    }

    /**
     * Every entry of a grant that settles any of it, and what undoes each
     *
     * @return Collection<int, Settling>
     */
    private static function entries(?string $grantId = null): Collection
    {
        return TreasuryEntryModel::query()->toBase()->from('treasury_entries as entries')
            ->join('treasury_entries as originals', static fn (JoinClause $join): JoinClause => $join->on('originals.id', '=', DB::raw('coalesce(entries.reverses_entry_id, entries.id)')))
            ->join('treasury_pendings as pendings', 'pendings.id', '=', 'originals.settles_pending_id')
            ->join('treasury_grant_shares as shares', 'shares.entry_id', '=', 'entries.id')
            ->where('pendings.origin', PendingOrigin::Opening->value)
            ->where('pendings.direction', PendingDirection::Payable->value)
            ->when($grantId !== null, static fn ($query) => $query->where('shares.grant_id', $grantId))
            ->orderBy('entries.id')
            ->orderBy('shares.grant_id')
            ->select('entries.id', 'originals.id as original', 'pendings.id as pending', 'shares.grant_id', 'shares.kind', 'shares.counted_cents', 'entries.fiscal_year_id', 'entries.settled_cents')
            ->get()
            ->map(static fn (object $row): object => (object) [
                'id' => (string) $row->id, 'original' => (string) $row->original, 'pending' => (string) $row->pending, 'grant' => (string) $row->grant_id, 'kind' => (string) $row->kind,
                'year' => (string) $row->fiscal_year_id, 'settled' => -self::cents($row->settled_cents), 'shared' => self::cents($row->counted_cents),
            ]);
    }

    private static function cents(mixed $sum): int
    {
        return is_numeric($sum) ? (int) $sum : 0;
    }
}
