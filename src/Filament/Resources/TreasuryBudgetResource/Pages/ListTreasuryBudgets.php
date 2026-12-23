<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;

final class ListTreasuryBudgets extends ListRecords
{
    protected static string $resource = TreasuryBudgetResource::class;

    public function getTitle(): string
    {
        return TreasuryBudgetResource::getNavigationLabel();
    }
}
