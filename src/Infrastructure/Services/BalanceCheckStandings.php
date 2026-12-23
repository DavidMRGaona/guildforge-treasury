<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Treasury\Application\DTOs\AccountChecksDTO;
use Modules\Treasury\Application\DTOs\BalanceCheckStandingDTO;
use Modules\Treasury\Application\Services\BalanceCheckStandingsInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;

final readonly class BalanceCheckStandings implements BalanceCheckStandingsInterface
{
    public function __construct(
        private TreasuryBalancesInterface $balances,
        private AccountRepositoryInterface $accounts,
        private TreasurySettingsInterface $settings,
        private TimezoneServiceInterface $timezones,
    ) {}

    public function ofAccount(string $accountId): array
    {
        return $this->standings($this->newestFirst()->where('account_id', $accountId)->get());
    }

    public function summaries(): array
    {
        $checks = $this->newestFirst()->get();
        $standings = $this->standings($checks);
        $summaries = [];

        foreach ($checks->groupBy('account_id') as $accountId => $ofAccount) {
            $summaries[(string) $accountId] = $this->summary($ofAccount, $standings);
        }

        return $summaries;
    }

    public function summaryOf(string $accountId): ?AccountChecksDTO
    {
        $checks = $this->newestFirst()->where('account_id', $accountId)->get();

        return $checks->isEmpty() ? null : $this->summary($checks, $this->standings($checks));
    }

    public function uncheckedOn(DateTimeImmutable $day): array
    {
        $balances = $this->balances->accounts($day);
        $unclassified = $this->settings->current()->unclassifiedAccountId;
        $later = $this->addedAfter($day);
        $last = [];

        foreach ($this->newestFirst()->whereDate('checked_on', $day->format('Y-m-d'))->get() as $check) {
            $last[$check->account_id] ??= $check->real_cents;
        }

        return array_values(array_filter($this->accounts->all(), static function (Account $account) use ($balances, $unclassified, $later, $last): bool {
            $book = ($balances[$account->id] ?? Money::zero())->cents;

            return $account->id !== $unclassified && ! isset($later[$account->id]) && ($account->isActive || $book !== 0) && ($last[$account->id] ?? null) !== $book;
        }));
    }

    /**
     * The accounts added after a day that nothing of the ledger puts there by then
     *
     * @return array<string, true> by id
     */
    private function addedAfter(DateTimeImmutable $day): array
    {
        $on = $day->format('Y-m-d');
        // The end of that day where people are
        $until = $this->timezones->displayDayRange($on)[1];
        $untilThen = static fn (Builder $entries): Builder => $entries->whereDate('occurred_on', '<=', $on);

        return array_fill_keys(TreasuryAccountModel::query()
            ->where('created_at', '>=', $until)
            ->whereDoesntHave('openingBalance', static fn (Builder $opening): Builder => $opening->where('amount_cents', '!=', 0))
            ->whereDoesntHave('entries', $untilThen)
            ->whereDoesntHave('entriesTo', $untilThen)
            ->pluck('id')
            ->all(), true);
    }

    /**
     * @param  Collection<int, TreasuryBalanceCheckModel>  $checks  of any account, newest first
     * @return array<string, BalanceCheckStandingDTO>
     */
    private function standings(Collection $checks): array
    {
        $days = [];

        foreach ($checks as $check) {
            $days[$check->account_id][] = new DateTimeImmutable($check->checked_on->format('Y-m-d'));
        }

        $books = $this->balances->onDays($days);
        $standings = [];
        $seen = [];

        foreach ($checks as $check) {
            $on = $check->checked_on->format('Y-m-d');
            $book = $books[$check->account_id][$on];
            $standings[$check->id] = new BalanceCheckStandingDTO($book, Money::fromCents($check->real_cents)->minus($book), ! isset($seen[$check->account_id][$on]));
            $seen[$check->account_id][$on] = true;
        }

        return $standings;
    }

    /**
     * @param  Collection<int, TreasuryBalanceCheckModel>  $checks  of one account, newest first
     * @param  array<string, BalanceCheckStandingDTO>  $standings
     */
    private function summary(Collection $checks, array $standings): AccountChecksDTO
    {
        $offOn = null;
        $offBy = null;

        foreach ($checks as $check) {
            $standing = $standings[$check->id];

            if (! $standing->counts) {
                continue;
            }

            $on = new DateTimeImmutable($check->checked_on->format('Y-m-d'));

            if ($standing->difference->cents === 0) {
                return new AccountChecksDTO($on, $offOn, $offBy);
            }

            // Only the last day is told: the ones before are in the list of checks
            $offOn ??= $on;
            $offBy ??= $standing->difference;
        }

        return new AccountChecksDTO(null, $offOn, $offBy);
    }

    /**
     * By day, and those of the same day by when they were made, which their ids follow
     *
     * @return Builder<TreasuryBalanceCheckModel>
     */
    private function newestFirst(): Builder
    {
        return TreasuryBalanceCheckModel::query()->orderByDesc('checked_on')->orderByDesc('id');
    }
}
