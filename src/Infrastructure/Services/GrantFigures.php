<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Closure;
use Illuminate\Database\Query\Builder;
use Modules\Treasury\Application\DTOs\GrantFiguresDTO;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantShareModel;

final readonly class GrantFigures implements GrantFiguresInterface
{
    public function of(string $grantId): GrantFiguresDTO
    {
        return $this->ofEach([$grantId])[$grantId];
    }

    public function ofEach(array $grantIds): array
    {
        return $grantIds === [] ? [] : $this->figures(static fn (Builder $shares): Builder => $shares->whereIn('shares.grant_id', $grantIds), $grantIds);
    }

    public function ofYear(string $fiscalYearId): array
    {
        return $this->figures(static fn (Builder $shares): Builder => $shares->where('entries.fiscal_year_id', $fiscalYearId));
    }

    public function untilYear(string $fiscalYearId): array
    {
        return $this->figures(static fn (Builder $shares): Builder => $shares->whereIn('entries.fiscal_year_id', TreasuryFiscalYearModel::query()
            ->select('id')
            ->where('position', '<=', TreasuryFiscalYearModel::query()->whereKey($fiscalYearId)->select('position'))));
    }

    /**
     * @param  Closure(Builder): Builder  $which
     * @param  list<string>  $always  grants told though nothing is shared to them
     * @return array<string, GrantFiguresDTO>
     */
    private function figures(Closure $which, array $always = []): array
    {
        $cents = array_fill_keys($always, []);
        $rows = $which(TreasuryGrantShareModel::query()->toBase()->from('treasury_grant_shares as shares')
            ->join('treasury_entries as entries', 'entries.id', '=', 'shares.entry_id'))
            ->groupBy('shares.grant_id', 'shares.kind')
            ->select('shares.grant_id', 'shares.kind')
            ->selectRaw('sum(shares.counted_cents) as cents')
            ->get();
        foreach ($rows as $row) {
            $cents[(string) $row->grant_id][(string) $row->kind] = (int) $row->cents;
        }

        return $this->figuresOf($cents);
    }

    /**
     * @param  array<string, array<string, int>>  $cents  by grant and kind
     * @return array<string, GrantFiguresDTO> by grant
     */
    private function figuresOf(array $cents): array
    {
        $grants = TreasuryGrantModel::query()->whereKey(array_keys($cents))->get(['id', 'status', 'granted_cents'])->keyBy('id');
        $figures = [];
        foreach ($cents as $grantId => $sums) {
            $of = static fn (GrantShareKind $kind): Money => Money::fromCents($sums[$kind->value] ?? 0);
            $figures[$grantId] = new GrantFiguresDTO($grants->get($grantId)?->granted(), $of(GrantShareKind::Received), $of(GrantShareKind::Spent), $of(GrantShareKind::Repaid));
        }

        return $figures;
    }
}
