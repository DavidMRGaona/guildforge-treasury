<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\TellsWhenGone;
use Modules\Treasury\Filament\Support\TreasuryTexts;

/**
 * An entry with its vouchers, whether its year still takes changes or not
 */
final class ViewTreasuryEntry extends ViewRecord
{
    use TellsWhenGone;

    protected static string $resource = TreasuryEntryResource::class;

    public function getTitle(): string
    {
        return TreasuryTexts::text('entries.view_title');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            EntryActions::vouchers(),
            EntryActions::reverse(),
            ChangeHistory::entry(),
            EntryActions::delete(),
        ];
    }

    protected function goneText(): string
    {
        return 'entries.gone';
    }
}
