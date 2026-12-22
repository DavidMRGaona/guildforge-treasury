<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages;

use Filament\Resources\Pages\EditRecord;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Support\EditsBudgetDraft;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

final class EditTreasuryBudgetDraft extends EditRecord
{
    use EditsBudgetDraft;

    protected static string $resource = TreasuryBudgetResource::class;

    public function getTitle(): string
    {
        $year = $this->getRecord();

        return TreasuryTexts::text('budgets.edit.title', ['name' => $year instanceof TreasuryFiscalYearModel ? $year->label : '']);
    }

    protected function goneText(): string
    {
        return 'budgets.year_gone';
    }
}
