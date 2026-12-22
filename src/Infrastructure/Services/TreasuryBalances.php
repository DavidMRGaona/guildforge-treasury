<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Application\DTOs\ShortfallDTO;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryOpeningBalanceModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryOpeningEquityModel;

final readonly class TreasuryBalances implements TreasuryBalancesInterface
{
    public function accounts(?DateTimeImmutable $at = null): array
    {
        $cents = array_fill_keys(TreasuryAccountModel::query()->pluck('id')->all(), 0);

        foreach (TreasuryOpeningBalanceModel::query()->get() as $opening) {
            $cents[$opening->account_id] += $opening->amount_cents;
        }

        foreach ($this->sums('account_id', $at) as $id => $sum) {
            $cents[$id] += $sum;
        }

        // What a transfer takes from one account it adds to the other
        foreach ($this->sums('to_account_id', $at) as $id => $sum) {
            $cents[$id] -= $sum;
        }

        return array_map(Money::fromCents(...), $cents);
    }

    public function equity(?DateTimeImmutable $at = null): array
    {
        $left = [];
        $opened = TreasuryOpeningEquityModel::query()->pluck('amount_cents', 'category_id');
        $sums = $this->sums('category_id', $at);

        foreach (TreasuryCategoryModel::query()->whereNotNull('equity_kind')->get() as $category) {
            $kind = EquityKind::tryFrom((string) $category->equity_kind);

            // One of no kind there is has nothing to tell, and does not keep the others from it
            if ($kind instanceof EquityKind) {
                // Money coming in is more owed, and less of a deposit left with somebody
                $sum = ($sums[$category->id] ?? 0) * ($kind->isOwed() ? 1 : -1);
                $left[$category->id] = Money::fromCents((int) $opened->get($category->id, 0) + $sum);
            }
        }

        return $left;
    }

    public function shortfalls(): array
    {
        $shortfalls = [];

        foreach (TreasuryAccountModel::query()->where('type', AccountType::Cash->value)->orderBy('sort')->get() as $cash) {
            $shortfall = $this->shortfallOf($cash);

            if ($shortfall instanceof ShortfallDTO) {
                $shortfalls[] = $shortfall;
            }
        }

        $left = $this->equity();

        foreach (TreasuryCategoryModel::query()->whereIn('equity_kind', [EquityKind::Loan->value, EquityKind::Deposit->value])->orderBy('name')->get() as $category) {
            if ($left[$category->id]->isNegative()) {
                $shortfalls[] = new ShortfallDTO($category->id, $category->name, $left[$category->id], null);
            }
        }

        return $shortfalls;
    }

    /**
     * Day by day, as it was at the end of each: the entries of one day have no order
     */
    private function shortfallOf(TreasuryAccountModel $cash): ?ShortfallDTO
    {
        $days = [];

        foreach (['account_id' => 1, 'to_account_id' => -1] as $column => $sign) {
            $rows = TreasuryEntryModel::query()->toBase()
                ->where($column, $cash->id)
                ->groupBy('occurred_on')
                ->selectRaw('occurred_on as day, sum(effect_cents) as cents')
                ->get();

            foreach ($rows as $row) {
                // SQLite keeps a time beside the day
                $day = substr((string) $row->day, 0, 10);
                $days[$day] = ($days[$day] ?? 0) + $sign * (int) $row->cents;
            }
        }

        ksort($days);
        $balance = (int) TreasuryOpeningBalanceModel::query()->where('account_id', $cash->id)->sum('amount_cents');

        foreach ($days as $day => $cents) {
            $balance += $cents;

            if ($balance < 0) {
                return new ShortfallDTO($cash->id, $cash->name, Money::fromCents($balance), new DateTimeImmutable($day));
            }
        }

        return null;
    }

    /**
     * What the entries do, by what one of their columns names
     *
     * @return array<string, int>
     */
    private function sums(string $column, ?DateTimeImmutable $at): array
    {
        $sums = [];
        $rows = TreasuryEntryModel::query()
            ->whereNotNull($column)
            ->when($at instanceof DateTimeImmutable, static fn (Builder $query): Builder => $query->whereDate('occurred_on', '<=', $at?->format('Y-m-d') ?? ''))
            ->toBase()
            ->groupBy($column)
            ->select($column.' as id')
            ->selectRaw('sum(effect_cents) as cents')
            ->get();

        foreach ($rows as $row) {
            $sums[(string) $row->id] = (int) $row->cents;
        }

        return $sums;
    }
}
