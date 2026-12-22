<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ActivityActions;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ViewTreasuryActivity extends ViewRecord
{
    use TellsWhenGone;

    protected static string $resource = TreasuryActivityResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecordTitle();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            Action::make('entries')
                ->label(TreasuryTexts::text('activities.see_entries'))
                ->icon('heroicon-o-banknotes')
                ->color('gray')
                ->url(fn (): string => TreasuryEntryResource::urlOfActivity((string) $this->getRecord()->getKey())),
            ActivityActions::archive(),
            ActivityActions::recover(),
            ChangeHistory::activity(),
            ActivityActions::delete(),
        ];
    }

    protected function goneText(): string
    {
        return 'activities.gone';
    }
}
