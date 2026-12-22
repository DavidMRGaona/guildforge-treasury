<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent\Repositories;

use Illuminate\Database\Eloquent\Collection;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Repositories\OpeningRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\EquityPosition;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\OpeningBalance;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryOpeningBalanceModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryOpeningEquityModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * The opening of the first fiscal year. Called with the treasury locked, inside a transaction.
 */
final readonly class EloquentOpeningRepository implements OpeningRepositoryInterface
{
    public function of(string $fiscalYearId): Opening
    {
        return new Opening(
            array_values(TreasuryOpeningBalanceModel::query()
                ->where('fiscal_year_id', $fiscalYearId)
                ->get()
                ->map(static fn (TreasuryOpeningBalanceModel $row): OpeningBalance => new OpeningBalance($row->account_id, Money::fromCents($row->amount_cents)))
                ->all()),
            array_values(TreasuryOpeningEquityModel::query()
                ->with('category')
                ->where('fiscal_year_id', $fiscalYearId)
                ->orderBy('sort')
                ->get()
                ->map(static fn (TreasuryOpeningEquityModel $row): EquityPosition => new EquityPosition(
                    $row->category_id,
                    EquityKind::from((string) $row->category->equity_kind),
                    CatalogueName::fromString($row->category->name),
                    Money::fromCents($row->amount_cents),
                ))
                ->all()),
            array_values($this->pendingsOf($fiscalYearId)
                ->map(static fn (TreasuryPendingModel $row): Pending => new Pending($row->id, PendingDirection::from($row->direction), $row->concept, Money::fromCents($row->amount_cents)))
                ->all()),
        );
    }

    public function replace(string $fiscalYearId, Opening $opening): void
    {
        $this->replaceBalances($fiscalYearId, $opening->balances);
        $this->replaceEquity($fiscalYearId, $opening->equity);
        $this->replacePendings($fiscalYearId, $opening->pendings);
    }

    public function forget(string $fiscalYearId): void
    {
        $this->replace($fiscalYearId, new Opening([], [], []));
    }

    public function balanceOf(string $accountId): ?Money
    {
        $balance = TreasuryOpeningBalanceModel::query()->where('account_id', $accountId)->first();

        return $balance instanceof TreasuryOpeningBalanceModel ? Money::fromCents($balance->amount_cents) : null;
    }

    public function hasCategory(string $categoryId): bool
    {
        return TreasuryOpeningEquityModel::query()->where('category_id', $categoryId)->exists();
    }

    public function nameTakenElsewhere(EquityPosition $position, ?string $fiscalYearId): bool
    {
        $own = TreasuryOpeningEquityModel::query()->where('fiscal_year_id', $fiscalYearId)->pluck('category_id');
        $keepsItsOwn = $position->categoryId !== null && $own->contains($position->categoryId);

        return $this->named($position->name, $own->all())
            ->contains(static fn (TreasuryCategoryModel $other): bool => $keepsItsOwn || $other->equity_kind !== $position->kind->value);
    }

    /**
     * Those with the name, compared in PHP: lower() in SQLite only folds ASCII, and the list is short
     *
     * @param  array<array-key, mixed>  $except
     * @return Collection<int, TreasuryCategoryModel>
     */
    private function named(CatalogueName $name, array $except): Collection
    {
        return TreasuryCategoryModel::query()
            ->whereNotIn('id', $except)
            ->get()
            ->filter(static fn (TreasuryCategoryModel $category): bool => mb_strtolower($category->name) === $name->comparisonKey());
    }

    /**
     * An account that held nothing keeps no row: nothing holds it back from being deleted
     *
     * @param  list<OpeningBalance>  $balances
     */
    private function replaceBalances(string $fiscalYearId, array $balances): void
    {
        $kept = [];

        foreach ($balances as $balance) {
            if ($balance->amount->cents === 0) {
                continue;
            }

            $kept[] = $balance->accountId;
            TreasuryOpeningBalanceModel::query()->updateOrCreate(
                ['fiscal_year_id' => $fiscalYearId, 'account_id' => $balance->accountId],
                ['amount_cents' => $balance->amount->cents],
            );
        }

        TreasuryOpeningBalanceModel::query()->where('fiscal_year_id', $fiscalYearId)->whereNotIn('account_id', $kept)->delete();
    }

    /**
     * @param  list<EquityPosition>  $positions
     */
    private function replaceEquity(string $fiscalYearId, array $positions): void
    {
        $stored = TreasuryOpeningEquityModel::query()->with('category')->where('fiscal_year_id', $fiscalYearId)->get()->toBase()->keyBy('category_id');
        $given = array_filter(array_map(static fn (EquityPosition $position): ?string => $position->categoryId, $positions));

        foreach ($stored->except($given) as $row) {
            $row->delete();
            $row->category->delete();
        }

        $stored = $stored->only($given);

        // Out of the way first, so two that swap names never meet at the unique index
        foreach ($stored as $row) {
            $row->category->update(['name' => $row->category_id]);
        }

        foreach ($positions as $sort => $position) {
            // Taken out as it is used: the same id given twice names it only once
            $row = $position->categoryId === null ? null : $stored->pull($position->categoryId);
            $category = $row instanceof TreasuryOpeningEquityModel
                ? $row->category
                : $this->named($position->name, [])->firstWhere('equity_kind', $position->kind->value) ?? new TreasuryCategoryModel;
            $category->fill([
                'name' => $position->name->value,
                'type' => CategoryType::Equity->value,
                'equity_kind' => $position->kind->value,
            ])->save();

            ($row ?? new TreasuryOpeningEquityModel)->fill([
                'fiscal_year_id' => $fiscalYearId,
                'category_id' => $category->id,
                'amount_cents' => $position->amount->cents,
                'sort' => $sort,
            ])->save();
        }
    }

    /**
     * @param  list<Pending>  $pendings
     */
    private function replacePendings(string $fiscalYearId, array $pendings): void
    {
        $stored = $this->pendingsOf($fiscalYearId)->toBase()->keyBy('id');

        foreach ($pendings as $sort => $pending) {
            $row = $pending->id === null ? null : $stored->pull($pending->id);

            ($row ?? new TreasuryPendingModel)->fill([
                'fiscal_year_id' => $fiscalYearId,
                'origin' => PendingOrigin::Opening->value,
                'direction' => $pending->direction->value,
                'concept' => $pending->concept,
                'amount_cents' => $pending->amount->cents,
                'sort' => $sort,
            ])->save();
        }

        $stored->each(static fn (TreasuryPendingModel $row): ?bool => $row->delete());
    }

    /**
     * @return Collection<int, TreasuryPendingModel>
     */
    private function pendingsOf(string $fiscalYearId): Collection
    {
        return TreasuryPendingModel::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('origin', PendingOrigin::Opening->value)
            ->orderBy('sort')
            ->get();
    }
}
