<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Contracts\HasTable;

/**
 * For the pages with a table whose rows have dialogs: Filament closes the dialog of a row that is not there any
 * more without a word, and this says it
 *
 * @phpstan-require-implements HasTable
 */
trait TellsWhenRowIsGone
{
    /**
     * What is said, as a text of the module
     */
    abstract protected function goneText(): string;

    /**
     * What is said of a row, when the page is of something else that may be gone too
     */
    protected function rowGoneText(): string
    {
        return $this->goneText();
    }

    #[Unexposed]
    public function bootedInteractsWithTable(): void
    {
        $id = $this->mountedActions[0]['context']['recordKey'] ?? null;
        parent::bootedInteractsWithTable();

        if (is_string($id) && $this->mountedActions === [] && $this->getTable()->getQuery()?->clone()->whereKey($id)->doesntExist() === true) {
            EntryActions::tell(TreasuryTexts::text($this->rowGoneText()));
        }
    }
}
