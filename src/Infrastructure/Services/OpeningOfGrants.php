<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Contracts\Database\Query\Builder;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryWriteOffModel;

/**
 * What became, by the end of a year, of what the opening had to be collected of each grant. What
 * settles it only moves it from what is pending to the bank. What came in past it is money of the
 * grant like any other, and what was given up, or settled for less, never came in. In cents, by grant.
 */
final readonly class OpeningOfGrants
{
    /**
     * @param  array<string, int>  $toCollect  as the opening had it, collected since or not
     * @param  array<string, int>  $over  what came in past it until then
     * @param  array<string, int>  $overInAll  until now, later years included
     * @param  array<string, int>  $lost  what was given up until then, or settled for less
     * @param  array<string, int>  $lostInAll  until now, later years included
     * @param  list<array{grant: string, category: string, activity: string|null, cents: int}>  $overInYear  what of it came in in the year, as the ledger books it
     */
    private function __construct(
        public array $toCollect,
        public array $over,
        public array $overInAll,
        public array $lost,
        public array $lostInAll,
        public array $overInYear,
    ) {}

    public static function until(FiscalYear $year): self
    {
        $toCollect = self::sums(TreasuryPendingModel::query()->ofOpeningToCollect()->whereNotNull('grant_id')->toBase()
            ->groupBy('grant_id')
            ->select('grant_id')
            ->selectRaw('sum(amount_cents) as cents'));
        $givenUp = static fn (): Builder => TreasuryWriteOffModel::query()->toBase()->from('treasury_write_offs as write_offs')
            ->join('treasury_pendings as pendings', 'pendings.id', '=', 'write_offs.pending_id')
            ->where('pendings.direction', PendingDirection::Receivable->value)
            ->whereNotNull('pendings.grant_id')
            ->groupBy('pendings.grant_id')
            ->select('pendings.grant_id')
            ->selectRaw('sum(write_offs.amount_cents) as cents');
        $byThen = TreasuryFiscalYearModel::query()->where('position', '<=', $year->position)->pluck('id')->all();
        [$lost, $lostInAll] = [self::sums($givenUp()->whereIn('write_offs.fiscal_year_id', $byThen)), self::sums($givenUp())];
        [$over, $overInAll, $overInYear] = [[], [], []];

        foreach (self::differences($year->id, $byThen) as $entry) {
            $over[$entry->grant_id] = ($over[$entry->grant_id] ?? 0) + max(0, $entry->until);
            $lost[$entry->grant_id] = ($lost[$entry->grant_id] ?? 0) + max(0, -$entry->until);
            $overInAll[$entry->grant_id] = ($overInAll[$entry->grant_id] ?? 0) + max(0, $entry->in_all);
            $lostInAll[$entry->grant_id] = ($lostInAll[$entry->grant_id] ?? 0) + max(0, -$entry->in_all);
            // Undone in the year, it is below zero
            $inYear = max(0, $entry->until) - max(0, $entry->until - $entry->in_year);

            if ($inYear !== 0) {
                $overInYear[] = ['grant' => $entry->grant_id, 'category' => $entry->category_id, 'activity' => $entry->activity_id, 'cents' => $inYear];
            }
        }

        return new self($toCollect, $over, $overInAll, $lost, $lostInAll, $overInYear);
    }

    public function overInYearOf(string $grantId): int
    {
        return array_sum(array_column(array_filter($this->overInYear, static fn (array $over): bool => $over['grant'] === $grantId), 'cents'));
    }

    /**
     * What each entry that settles one of them is worth over what it settles, with what undoes it
     *
     * @param  array<mixed>  $byThen  the ids of the years until then
     * @return list<object{grant_id: string, category_id: string, activity_id: string|null, until: int, in_year: int, in_all: int}>
     */
    private static function differences(string $yearId, array $byThen): array
    {
        $rows = TreasuryEntryModel::collectedOfGrants()
            ->groupBy('originals.id', 'originals.category_id', 'originals.activity_id', 'pendings.grant_id', 'entries.fiscal_year_id')
            ->orderBy('originals.id')
            ->select('originals.id', 'originals.category_id', 'originals.activity_id', 'pendings.grant_id', 'entries.fiscal_year_id')
            ->selectRaw('sum(entries.effect_cents - entries.settled_cents) as cents')
            ->get()
            ->groupBy('id');
        $entries = [];

        foreach ($rows as $years) {
            $first = $years->firstOrFail();
            $entries[] = (object) [
                'grant_id' => (string) $first->grant_id,
                'category_id' => (string) $first->category_id,
                'activity_id' => $first->activity_id === null ? null : (string) $first->activity_id,
                'until' => (int) $years->whereIn('fiscal_year_id', $byThen)->sum('cents'),
                'in_year' => (int) $years->where('fiscal_year_id', $yearId)->sum('cents'),
                'in_all' => (int) $years->sum('cents'),
            ];
        }

        return $entries;
    }

    /**
     * @return array<string, int>
     */
    private static function sums(Builder $byGrant): array
    {
        $cents = [];

        foreach ($byGrant->get() as $row) {
            $cents[(string) $row->grant_id] = (int) $row->cents;
        }

        return $cents;
    }
}
