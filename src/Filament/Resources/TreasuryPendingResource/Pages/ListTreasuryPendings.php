<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryPendingResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ListTreasuryPendings extends ListRecords
{
    use TellsWhenRowIsGone;

    protected static string $resource = TreasuryPendingResource::class;

    public function getTitle(): string
    {
        return TreasuryTexts::text('pendings.title');
    }

    public function getSubheading(): string
    {
        return TreasuryTexts::text('pendings.subheading');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(TreasuryTexts::text('pendings.create')), ChangeHistory::deletedPendings()];
    }

    protected function goneText(): string
    {
        return 'pendings.gone';
    }
}
