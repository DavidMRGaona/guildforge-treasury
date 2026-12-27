<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\FiscalYearResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\FiscalYearActions;
use Modules\Treasury\Filament\Support\KeepsToAPageWithRows;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ListFiscalYears extends ListRecords
{
    use HasKnowledgeGuideAction;
    use KeepsToAPageWithRows;

    protected static string $resource = FiscalYearResource::class;

    public function getTitle(): string
    {
        return TreasuryTexts::text('years.title');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [FiscalYearActions::openFirst(), FiscalYearActions::openNext(), ChangeHistory::opening(), ...array_filter([$this->knowledgeGuideAction('treasury.panel.treasury')])];
    }
}
