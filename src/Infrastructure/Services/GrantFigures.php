<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Closure;
use Illuminate\Database\Query\Builder;
use Modules\Treasury\Application\DTOs\GrantFiguresDTO;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;

final readonly class GrantFigures implements GrantFiguresInterface
{
    /** Beside the kinds of the shares: what settles something the opening had to be collected */
    private const string COLLECTED = 'collected';

    public function of(string $grantId): GrantFiguresDTO
    {
        return $this->ofEach([$grantId])[$grantId];
    }

    public function ofEach(array $grantIds): array
    {
        return $grantIds === [] ? [] : $this->figures(
            static fn (Builder $shares): Builder => $shares->whereIn('shares.grant_id', $grantIds),
            static fn (Builder $collected): Builder => $collected->whereIn('pendings.grant_id', $grantIds),
            $grantIds,
            isWithBefore: true,
        );
    }

    public function ofYear(string $fiscalYearId): array
    {
        $inIt = static fn (Builder $entries): Builder => $entries->where('entries.fiscal_year_id', $fiscalYearId);

        return $this->figures($inIt, $inIt, [], isWithBefore: false);
    }

    public function untilYear(string $fiscalYearId): array
    {
        $byThen = static fn (Builder $entries): Builder => $entries->whereIn('entries.fiscal_year_id', TreasuryFiscalYearModel::query()
            ->select('id')
            ->where('position', '<=', TreasuryFiscalYearModel::query()->whereKey($fiscalYearId)->select('position')));
        /** @var list<string> $hadBefore */
        $hadBefore = TreasuryGrantModel::query()->withBefore()->pluck('id')->all();

        return $this->figures($byThen, $byThen, $hadBefore, isWithBefore: true);
    }

    /**
     * @param  Closure(Builder): Builder  $whichShares
     * @param  Closure(Builder): Builder  $whichCollected
     * @param  list<string>  $always  grants told though the ledger says nothing of them
     * @param  bool  $isWithBefore  whether what there was before the first fiscal year counts too
     * @return array<string, GrantFiguresDTO> by grant
     */
    private function figures(Closure $whichShares, Closure $whichCollected, array $always, bool $isWithBefore): array
    {
        $cents = array_fill_keys($always, []);
        $shares = $whichShares(TreasuryGrantShareModel::query()->toBase()->from('treasury_grant_shares as shares')
            ->join('treasury_entries as entries', 'entries.id', '=', 'shares.entry_id'))
            ->groupBy('shares.grant_id', 'shares.kind')
            ->select('shares.grant_id', 'shares.kind')
            ->selectRaw('sum(shares.counted_cents) as cents')
            ->get();

        foreach ($shares as $row) {
            $cents[(string) $row->grant_id][(string) $row->kind] = (int) $row->cents;
        }

        $collected = $whichCollected(TreasuryEntryModel::collectedOfGrants())
            ->groupBy('pendings.grant_id')
            ->select('pendings.grant_id')
            ->selectRaw('sum(entries.effect_cents) as cents')
            ->get();

        foreach ($collected as $row) {
            $cents[(string) $row->grant_id][self::COLLECTED] = (int) $row->cents;
        }

        $grants = TreasuryGrantModel::query()->whereKey(array_keys($cents))->get(['id', 'status', 'granted_cents', 'received_before_cents', 'spent_before_cents'])->keyBy('id');
        $figures = [];

        foreach ($cents as $grantId => $sums) {
            $figures[$grantId] = $this->figuresOf($grants->get($grantId), $sums, $isWithBefore);
        }

        return $figures;
    }

    /**
     * @param  array<string, int>  $sums  cents, by kind
     */
    private function figuresOf(?TreasuryGrantModel $grant, array $sums, bool $isWithBefore): GrantFiguresDTO
    {
        $of = static fn (string $kind): Money => Money::fromCents($sums[$kind] ?? 0);
        $receivedBefore = Money::fromCents($isWithBefore ? $grant->received_before_cents ?? 0 : 0);
        $spentBefore = Money::fromCents($isWithBefore ? $grant->spent_before_cents ?? 0 : 0);

        return new GrantFiguresDTO(
            granted: $grant?->granted(),
            received: $of(GrantShareKind::Received->value)->plus($of(self::COLLECTED))->plus($receivedBefore),
            spent: $of(GrantShareKind::Spent->value)->plus($spentBefore),
            repaid: $of(GrantShareKind::Repaid->value),
            collected: $of(self::COLLECTED),
            receivedBefore: $receivedBefore,
            spentBefore: $spentBefore,
        );
    }
}
