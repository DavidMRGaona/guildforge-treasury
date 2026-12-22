<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Contracts\HasTable;

/**
 * For the pages with a table whose rows open dialogs: Filament closes the dialog of a row that is
 * not there any more without a word, so this says what happened.
 *
 * @phpstan-require-implements HasTable
 */
trait TellsWhenRowGone
{
    /**
     * What is said, as a text of the module
     */
    abstract protected function rowGoneText(): string;

    #[Unexposed]
    public function bootedInteractsWithTable(): void
    {
        $key = $this->mountedActions[0]['context']['recordKey'] ?? null;
        parent::bootedInteractsWithTable();

        if (is_string($key) && $this->mountedActions === [] && $this->getTable()->getQuery()?->clone()->whereKey($key)->doesntExist() === true) {
            Notification::make()->danger()->title(TreasuryTexts::text($this->rowGoneText()))->persistent()->send();
        }
    }
}
