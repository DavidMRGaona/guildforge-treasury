<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;

final class ListTreasuryAccounts extends ListRecords
{
    protected static string $resource = TreasuryAccountResource::class;

    public function getTitle(): string
    {
        return TreasuryAccountResource::getNavigationLabel();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
