<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Application\DTOs\ShortfallDTO;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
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

    public function onDays(array $days): array
    {
        if ($days === []) {
            return [];
        }

        $moves = $this->movesOf(array_keys($days));
        $opened = TreasuryOpeningBalanceModel::query()->whereIn('account_id', array_keys($days))->pluck('amount_cents', 'account_id');
        $balances = [];

        foreach ($days as $accountId => $ofAccount) {
            $asked = array_unique(array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d'), $ofAccount));
            sort($asked);
            $left = $moves[$accountId] ?? [];
            $balance = (int) $opened->get($accountId, 0);
            $balances[$accountId] = [];

            foreach ($asked as $day) {
                while ($left !== [] && array_key_first($left) <= $day) {
                    $balance += array_shift($left);
                }

                $balances[$accountId][$day] = Money::fromCents($balance);
            }
        }

        return $balances;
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

    public function shortfalls(?DateTimeImmutable $until = null): array
    {
        $shortfalls = $this->cashShortfalls($until);
        $left = $this->equity($until);

        foreach (TreasuryCategoryModel::query()->whereIn('equity_kind', [EquityKind::Loan->value, EquityKind::Deposit->value])->orderBy('name')->get() as $category) {
            if ($left[$category->id]->isNegative()) {
                $shortfalls[] = new ShortfallDTO($category->id, $category->name, $left[$category->id], null);
            }
        }

        return $shortfalls;
    }

    /**
     * @return list<ShortfallDTO>
     */
    private function cashShortfalls(?DateTimeImmutable $until): array
    {
        // Years are approved in order, so what comes after this day may still be put right
        $year = TreasuryFiscalYearModel::query()->where('status', '!=', FiscalYearStatus::Approved->value)->orderBy('position')->first();

        if (! $year instanceof TreasuryFiscalYearModel) {
            return [];
        }

        $from = new DateTimeImmutable($year->starts_on->format('Y-m-d'));
        $boxes = TreasuryAccountModel::query()->where('type', AccountType::Cash->value)->orderBy('sort')->get();

        return array_values(array_filter($boxes->map(fn (TreasuryAccountModel $cash): ?ShortfallDTO => $this->shortfallOf($cash, $from, $until))->all()));
    }

    /**
     * Day by day from the opening, as it was at the end of each: the entries of one day have no
     * order. Only the days given count. What was already short by then does too, until
     * an entry moves it: it may be put right with one.
     */
    private function shortfallOf(TreasuryAccountModel $cash, DateTimeImmutable $from, ?DateTimeImmutable $until): ?ShortfallDTO
    {
        $balance = (int) TreasuryOpeningBalanceModel::query()->where('account_id', $cash->id)->sum('amount_cents');

        foreach ($this->movesOf([$cash->id])[$cash->id] ?? [] as $day => $cents) {
            if ($until instanceof DateTimeImmutable && $day > $until->format('Y-m-d')) {
                break;
            }

            $balance += $cents;

            if ($balance < 0 && $day >= $from->format('Y-m-d')) {
                return new ShortfallDTO($cash->id, $cash->name, Money::fromCents($balance), new DateTimeImmutable($day));
            }
        }

        return $balance < 0 ? new ShortfallDTO($cash->id, $cash->name, Money::fromCents($balance), $from) : null;
    }

    /**
     * What the entries of each day do to each account, from the oldest day
     *
     * @param  list<string>  $accountIds
     * @return array<string, array<string, int>> by account id, and then by day, as Y-m-d
     */
    private function movesOf(array $accountIds): array
    {
        $moves = [];

        foreach (['account_id' => 1, 'to_account_id' => -1] as $column => $sign) {
            $rows = TreasuryEntryModel::query()->toBase()
                ->whereIn($column, $accountIds)
                ->groupBy($column, 'occurred_on')
                ->select($column.' as account', 'occurred_on as day')
                ->selectRaw('sum(effect_cents) as cents')
                ->get();

            foreach ($rows as $row) {
                // SQLite keeps a time beside the day
                $day = substr((string) $row->day, 0, 10);
                $moves[(string) $row->account][$day] = ($moves[(string) $row->account][$day] ?? 0) + $sign * (int) $row->cents;
            }
        }

        foreach (array_keys($moves) as $accountId) {
            ksort($moves[$accountId]);
        }

        return $moves;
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
