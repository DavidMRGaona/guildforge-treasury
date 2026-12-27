<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;

final class ListTreasuryBudgets extends ListRecords
{
    use HasKnowledgeGuideAction;
    use KeepsToAPageWithRows;

    protected static string $resource = TreasuryBudgetResource::class;

    public function getTitle(): string
    {
        return TreasuryBudgetResource::getNavigationLabel();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('treasury.panel.budgets')]);
    }
}
