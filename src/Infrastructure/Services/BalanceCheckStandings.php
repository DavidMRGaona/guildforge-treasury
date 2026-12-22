<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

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
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;

final readonly class BalanceCheckStandings implements BalanceCheckStandingsInterface
{
    public function __construct(
        private TreasuryBalancesInterface $balances,
        private AccountRepositoryInterface $accounts,
        private TreasurySettingsInterface $settings,
    ) {}

    public function ofAccount(string $accountId): array
    {
        return $this->standings($accountId, $this->newestFirst()->where('account_id', $accountId)->get());
    }

    public function summaries(): array
    {
        $summaries = [];

        foreach ($this->newestFirst()->get()->groupBy('account_id') as $accountId => $checks) {
            $summaries[(string) $accountId] = $this->summary($checks, $this->standings((string) $accountId, $checks));
        }

        return $summaries;
    }

    public function uncheckedOn(DateTimeImmutable $day): array
    {
        $balances = $this->balances->accounts($day);
        $unclassified = $this->settings->current()->unclassifiedAccountId;
        $last = [];

        foreach ($this->newestFirst()->whereDate('checked_on', $day->format('Y-m-d'))->get() as $check) {
            $last[$check->account_id] ??= $check->real_cents;
        }

        return array_values(array_filter($this->accounts->all(), static function (Account $account) use ($balances, $unclassified, $last): bool {
            $book = ($balances[$account->id] ?? Money::zero())->cents;

            return $account->id !== $unclassified && ($account->isActive || $book !== 0) && ($last[$account->id] ?? null) !== $book;
        }));
    }

    /**
     * @param  Collection<int, TreasuryBalanceCheckModel>  $checks  of one account, newest first
     * @return array<string, BalanceCheckStandingDTO>
     */
    private function standings(string $accountId, Collection $checks): array
    {
        $day = static fn (TreasuryBalanceCheckModel $check): DateTimeImmutable => new DateTimeImmutable($check->checked_on->format('Y-m-d'));
        $books = $this->balances->onDays($accountId, array_values($checks->map($day)->all()));
        $standings = [];
        $seen = [];

        foreach ($checks as $check) {
            $on = $check->checked_on->format('Y-m-d');
            $standings[$check->id] = new BalanceCheckStandingDTO($books[$on], Money::fromCents($check->real_cents)->minus($books[$on]), ! isset($seen[$on]));
            $seen[$on] = true;
        }

        return $standings;
    }

    /**
     * @param  Collection<int, TreasuryBalanceCheckModel>  $checks  newest first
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
