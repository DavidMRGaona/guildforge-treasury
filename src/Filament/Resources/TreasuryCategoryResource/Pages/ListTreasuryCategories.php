<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;

final class ListTreasuryCategories extends ListRecords
{
    use HasKnowledgeGuideAction;
    use KeepsToAPageWithRows;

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
        return [CreateAction::make(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')])];
    }
}
