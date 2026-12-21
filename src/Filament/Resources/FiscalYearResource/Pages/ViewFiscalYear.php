<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\FiscalYearResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Support\FiscalYearActions;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ViewFiscalYear extends ViewRecord
{
    protected static string $resource = FiscalYearResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label(TreasuryTexts::text('opening.edit')),
            FiscalYearActions::delete(),
        ];
    }
}
