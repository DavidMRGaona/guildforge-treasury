<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;

final class ListTreasuryCategories extends ListRecords
{
    protected static string $resource = TreasuryCategoryResource::class;

    public function getTitle(): string
    {
        return TreasuryCategoryResource::getNavigationLabel();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
