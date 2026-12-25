<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\GrantAccountActions;
use Modules\Treasury\Filament\Support\GrantActions;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ViewTreasuryGrant extends ViewRecord
{
    use HasKnowledgeGuideAction;
    use TellsWhenGone;

    protected static string $resource = TreasuryGrantResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecordTitle();
    }

    /**
     * @return array<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            GrantActions::spend(),
            EditAction::make()->color('gray'),
            GrantAccountActions::menu(),
            Action::make('entries')
                ->label(TreasuryTexts::text('grants.see_entries'))
                ->icon('heroicon-o-banknotes')
                ->color('gray')
                ->url(fn (): string => TreasuryEntryResource::urlOfGrant((string) $this->getRecord()->getKey())),
            ChangeHistory::grant(),
            GrantActions::delete(),
            ...array_filter([$this->knowledgeGuideAction('treasury.panel.grants')]),
        ];
    }

    protected function goneText(): string
    {
        return 'grants.gone';
    }
}
