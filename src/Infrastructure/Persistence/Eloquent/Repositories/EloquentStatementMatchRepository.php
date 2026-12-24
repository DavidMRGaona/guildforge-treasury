<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Domain\Entities\StatementMatch;
use Modules\Treasury\Domain\Repositories\StatementMatchRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementMatchModel;

final readonly class EloquentStatementMatchRepository implements StatementMatchRepositoryInterface
{
    public function ofLine(string $lineId): array
    {
        return $this->matches(TreasuryStatementMatchModel::query()->where('line_id', $lineId));
    }

    public function ofImport(string $importId): array
    {
        return $this->matches(TreasuryStatementMatchModel::query()->whereHas('line', static fn (Builder $lines): Builder => $lines->where('import_id', $importId)));
    }

    public function ofEntry(string $entryId): array
    {
        return $this->matches(TreasuryStatementMatchModel::query()->where('entry_id', $entryId));
    }

    public function add(StatementMatch $match): bool
    {
        $now = now();

        // The unique key decides, and a second one does not abort the transaction (PostgreSQL)
        return TreasuryStatementMatchModel::query()->insertOrIgnore([
            ...(new TreasuryStatementMatchModel)->forceFill(['id' => $match->id, 'created_at' => $now, 'updated_at' => $now])->fill([
                'line_id' => $match->lineId,
                'entry_id' => $match->entryId,
                'account_id' => $match->accountId,
                'is_entered' => $match->isEntered,
                'matched_by' => $match->matchedBy,
            ])->getAttributes(),
        ]) === 1;
    }

    public function deleteOfLine(string $lineId): void
    {
        TreasuryStatementMatchModel::query()->where('line_id', $lineId)->delete();
    }

    public function isSettled(string $lineId): bool
    {
        return $this->settledAmong([$lineId]) !== [];
    }

    public function settledAmong(array $lineIds): array
    {
        return array_values(TreasuryStatementLineModel::query()->whereKey($lineIds)->settled()->pluck('id')->all());
    }

    public function matchedAmong(array $lineIds): array
    {
        return array_values(TreasuryStatementMatchModel::query()->whereIn('line_id', $lineIds)->distinct()->pluck('line_id')->all());
    }

    /**
     * @param  Builder<TreasuryStatementMatchModel>  $query
     * @return list<StatementMatch>
     */
    private function matches(Builder $query): array
    {
        return array_values($query->orderBy('id')->get()
            ->map(static fn (TreasuryStatementMatchModel $match): StatementMatch => new StatementMatch($match->id, $match->line_id, $match->entry_id, $match->account_id, $match->is_entered, $match->matched_by))
            ->all());
    }
}
