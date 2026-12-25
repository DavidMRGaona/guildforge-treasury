<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Widgets;

use App\Filament\Concerns\ChecksPermissions;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\AccountChecksDTO;
use Modules\Treasury\Application\Services\BalanceCheckStandingsInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\TreasuryTexts;

/**
 * What each account holds now, and until when it squares with what there really is. One switched off,
 * and the one for payments not classified yet, only while there is something in them, so the total is
 * always what the cards add up to.
 */
final class TreasuryBalancesWidget extends StatsOverviewWidget
{
    use ChecksPermissions;

    protected static ?int $sort = 16;

    /** The ledger does not change by the second: no need to ask again while the dashboard is open */
    protected ?string $pollingInterval = null;

    /**
     * As with the exports, only who may see the treasury, and once its first year is open
     */
    public static function canView(): bool
    {
        return self::userCan(TreasuryPermissions::VIEW_ANY) && app(FiscalYearRepositoryInterface::class)->any();
    }

    /**
     * Never four in a row, as Filament would with four of them: an amount of six figures leaves its € alone in the next line
     *
     * @return array<string, int>
     */
    protected function getColumns(): array
    {
        return ['@xl' => 2, '@4xl' => 3, '!@md' => 2, '!@xl' => 3];
    }

    protected function getHeading(): string
    {
        return $this->text('title');
    }

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $balances = app(TreasuryBalancesInterface::class)->accounts();
        $checks = app(BalanceCheckStandingsInterface::class)->summaries();
        $unclassified = app(TreasurySettingsInterface::class)->current()->unclassifiedAccountId;
        $total = Money::zero();
        $stats = [];

        foreach (app(AccountRepositoryInterface::class)->all() as $account) {
            $balance = $balances[$account->id] ?? Money::zero();
            $isUnclassified = $account->id === $unclassified;

            if ($balance->cents === 0 && ($isUnclassified || ! $account->isActive)) {
                continue;
            }

            $total = $total->plus($balance);
            $of = $checks[$account->id] ?? null;
            $stats[] = Stat::make($account->name->value, TreasuryTexts::money($balance))
                ->description($isUnclassified ? $this->text('unclassified') : $this->standing($of))
                ->color($isUnclassified || $balance->isNegative() || $of?->offOn !== null ? 'warning' : 'gray')
                ->url(TreasuryEntryResource::urlOfAccount($account->id));
        }

        return count($stats) < 2 ? $stats : [...$stats, Stat::make($this->text('total'), TreasuryTexts::money($total))];
    }

    private function standing(?AccountChecksDTO $checks): string
    {
        return match (true) {
            $checks?->offOn instanceof \DateTimeImmutable && $checks->offBy instanceof Money => $this->text('off', ['difference' => TreasuryTexts::signedMoney($checks->offBy), 'day' => $checks->offOn->format('d/m/Y')]),
            $checks?->squaredOn instanceof \DateTimeImmutable => $this->text('squared', ['day' => $checks->squaredOn->format('d/m/Y')]),
            default => TreasuryTexts::text('accounts.never_checked'),
        };
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('widgets.balances.'.$key, $replace);
    }
}
