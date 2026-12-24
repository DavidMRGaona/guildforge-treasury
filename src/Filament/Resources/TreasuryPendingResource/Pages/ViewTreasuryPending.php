<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\PendingActions;
use Modules\Treasury\Filament\Support\TellsWhenGone;

final class ViewTreasuryPending extends ViewRecord
{
    use TellsWhenGone;

    protected static string $resource = TreasuryPendingResource::class;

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
            PendingActions::settle(),
            EditAction::make()->color('gray'),
            PendingActions::writeOff(),
            PendingActions::undoWriteOff(),
            ChangeHistory::pending(),
            PendingActions::delete(),
        ];
    }

    protected function goneText(): string
    {
        return 'pendings.gone';
    }
}
