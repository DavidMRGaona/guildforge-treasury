<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages;

use Filament\Resources\Pages\EditRecord;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Support\EditsBudgetDraft;
use Modules\Treasury\Filament\Support\TreasuryTexts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;

final class EditActivityBudgetDraft extends EditRecord
{
    use EditsBudgetDraft;

    protected static string $resource = TreasuryActivityResource::class;

    public function getTitle(): string
    {
        $activity = $this->getRecord();

        return TreasuryTexts::text('budgets.edit.title', ['name' => $activity instanceof TreasuryActivityModel ? $activity->name : '']);
    }

    protected function goneText(): string
    {
        return 'activities.gone';
    }
}
