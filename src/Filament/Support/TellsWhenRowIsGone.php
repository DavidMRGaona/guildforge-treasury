<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Resources\Pages\ListRecords;
use Filament\Support\Components\Attributes\Unexposed;

/**
 * For the lists whose rows have dialogs: Filament closes the dialog of a row that is not there any
 * more without a word, and this says it
 *
 * @phpstan-require-extends ListRecords
 */
trait TellsWhenRowIsGone
{
    /**
     * What is said, as a text of the module
     */
    abstract protected function goneText(): string;

    #[Unexposed]
    public function bootedInteractsWithTable(): void
    {
        $id = $this->mountedActions[0]['context']['recordKey'] ?? null;
        parent::bootedInteractsWithTable();

        if (is_string($id) && $this->mountedActions === [] && static::getModel()::query()->whereKey($id)->doesntExist()) {
            EntryActions::tell(TreasuryTexts::text($this->goneText()));
        }
    }
}
