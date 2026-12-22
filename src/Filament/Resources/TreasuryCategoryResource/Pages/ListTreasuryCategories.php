<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;

final class ListTreasuryCategories extends ListRecords
{
    protected static string $resource = TreasuryCategoryResource::class;

    /** @var array<string, Money>|null worked out once per request */
    private ?array $left = null;

    /**
     * What is left of a loan, a deposit or money held for others; null for income and expense
     */
    public function leftOf(string $categoryId): ?Money
    {
        $this->left ??= app(TreasuryBalancesInterface::class)->equity();

        return $this->left[$categoryId] ?? null;
    }

    public function getTitle(): string
    {
        return TreasuryCategoryResource::getNavigationLabel();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
