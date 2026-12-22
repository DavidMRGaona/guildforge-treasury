<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;

final class ListTreasuryAccounts extends ListRecords
{
    protected static string $resource = TreasuryAccountResource::class;

    /** @var array<string, Money>|null worked out once per request */
    private ?array $balances = null;

    public function balanceOf(string $accountId): Money
    {
        $this->balances ??= app(TreasuryBalancesInterface::class)->accounts();

        return $this->balances[$accountId] ?? Money::zero();
    }

    public function getTitle(): string
    {
        return TreasuryAccountResource::getNavigationLabel();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
