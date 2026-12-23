<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\TellsWhenRowIsGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;

final class ListTreasuryGrants extends ListRecords
{
    use TellsWhenRowIsGone;

    protected static string $resource = TreasuryGrantResource::class;

    public function getTitle(): string
    {
        return TreasuryGrantResource::getNavigationLabel();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label(TreasuryTexts::text('grants.create')), ChangeHistory::deletedGrants()];
    }

    protected function goneText(): string
    {
        return 'grants.gone';
    }
}
