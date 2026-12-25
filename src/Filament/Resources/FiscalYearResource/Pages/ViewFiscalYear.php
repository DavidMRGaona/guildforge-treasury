<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\FiscalYearResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\FiscalYearActions;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

final class ViewFiscalYear extends ViewRecord
{
    use HasKnowledgeGuideAction;

    protected static string $resource = FiscalYearResource::class;

    public function getTitle(): string
    {
        $year = $this->getRecord();

        return TreasuryTexts::text('years.view_title', ['label' => $year instanceof TreasuryFiscalYearModel ? $year->label : '']);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            FiscalYearActions::closing(),
            EditAction::make()->label(TreasuryTexts::text('opening.edit')),
            ChangeHistory::opening()
                ->hidden(static fn (TreasuryFiscalYearModel $record): bool => ! $record->isFirst()),
            FiscalYearActions::delete(),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')]),
        ];
    }
}
