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
        return $this->figures(static fn (Builder $shares): Builder => $shares->where('shares.grant_id', $grantId))[$grantId]
            ?? $this->figuresOf($grantId, []);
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
     * @return array<string, GrantFiguresDTO>
     */
    private function figures(Closure $which): array
    {
        $cents = [];
        $rows = $which(TreasuryGrantShareModel::query()->toBase()->from('treasury_grant_shares as shares')
            ->join('treasury_entries as entries', 'entries.id', '=', 'shares.entry_id'))
            ->groupBy('shares.grant_id', 'shares.kind')
            ->select('shares.grant_id', 'shares.kind')
            ->selectRaw('sum(shares.counted_cents) as cents')
            ->get();
        foreach ($rows as $row) {
            $cents[(string) $row->grant_id][(string) $row->kind] = (int) $row->cents;
        }

        $figures = [];
        foreach ($cents as $grantId => $sums) {
            $figures[$grantId] = $this->figuresOf($grantId, $sums);
        }

        return $figures;
    }

    /**
     * @param  array<string, int>  $cents  by kind
     */
    private function figuresOf(string $grantId, array $cents): GrantFiguresDTO
    {
        $granted = TreasuryGrantModel::query()->whereKey($grantId)->value('granted_cents');
        $of = static fn (GrantShareKind $kind): Money => Money::fromCents($cents[$kind->value] ?? 0);

        return new GrantFiguresDTO(
            is_int($granted) ? Money::fromCents($granted) : null,
            $of(GrantShareKind::Received),
            $of(GrantShareKind::Spent),
            $of(GrantShareKind::Repaid),
        );
    }
}
