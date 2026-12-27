<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ListTreasuryActivities extends ListRecords
{
    use HasKnowledgeGuideAction;
    use KeepsToAPageWithRows;
    use TellsWhenRowIsGone;

    protected static string $resource = TreasuryActivityResource::class;

    public function getTitle(): string
    {
        return TreasuryActivityResource::getNavigationLabel();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(TreasuryTexts::text('activities.create')), ChangeHistory::deletedActivities(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.budgets')])];
    }

    protected function goneText(): string
    {
        return 'activities.gone';
    }
}
