<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ActivityActions;
use Modules\Treasury\Filament\Support\BudgetActions;
use Modules\Treasury\Filament\Support\BudgetExport;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ViewTreasuryActivity extends ViewRecord
{
    use HasKnowledgeGuideAction;
    use TellsWhenGone;

    protected static string $resource = TreasuryActivityResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecordTitle();
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        $draftUrl = static fn (string $id): string => TreasuryActivityResource::getUrl('budget-draft', ['record' => $id]);

        return [
            EditAction::make(),
            Action::make('entries')
                ->label(TreasuryTexts::text('activities.see_entries'))
                ->icon('heroicon-o-banknotes')
                ->color('gray')
                ->url(fn (): string => TreasuryEntryResource::urlOfActivity((string) $this->getRecord()->getKey())),
            // One button for all of it: the page has enough of them
            ActionGroup::make([
                BudgetActions::start($draftUrl),
                BudgetActions::edit($draftUrl),
                BudgetActions::fix(),
                BudgetActions::versions(),
                BudgetExport::action(),
                ChangeHistory::budget(),
                BudgetActions::delete(),
            ])
                ->label(TreasuryTexts::text('activities.fields.budget'))
                ->icon('heroicon-o-calculator')
                ->color('gray')
                ->button(),
            ActivityActions::archive(),
            ActivityActions::recover(),
            ChangeHistory::activity(),
            ActivityActions::delete(),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.budgets')]),
        ];
    }

    protected function goneText(): string
    {
        return 'activities.gone';
    }
}
