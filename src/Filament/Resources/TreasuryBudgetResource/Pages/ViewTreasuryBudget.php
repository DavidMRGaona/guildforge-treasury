<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Support\BudgetActions;
use Modules\Treasury\Filament\Support\BudgetExport;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

final class ViewTreasuryBudget extends ViewRecord
{
    use HasKnowledgeGuideAction;
    use TellsWhenGone;

    protected static string $resource = TreasuryBudgetResource::class;

    public function getTitle(): string
    {
        $year = $this->getRecord();

        return TreasuryTexts::text('budgets.view_title', ['year' => $year instanceof TreasuryFiscalYearModel ? $year->label : '']);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        $draftUrl = static fn (string $id): string => TreasuryBudgetResource::getUrl('draft', ['record' => $id]);

        return [
            BudgetActions::start($draftUrl),
            BudgetActions::edit($draftUrl),
            BudgetActions::approve(),
            BudgetActions::versions(),
            BudgetExport::action(),
            ChangeHistory::budget(),
            BudgetActions::delete(),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.budgets')]),
        ];
    }

    protected function goneText(): string
    {
        return 'budgets.year_gone';
    }
}
