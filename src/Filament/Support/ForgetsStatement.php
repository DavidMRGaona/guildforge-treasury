<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

/**
 * For the page with «Importar extracto»: the file names people, so it goes as soon as the dialog
 * closes, once imported, refused or given up. One left with the page closed goes with the core's
 * pruning of uploads.
 */
trait ForgetsStatement
{
    public function unmountAction(bool|string|null $cancelParentActions = null): void
    {
        ImportStatementAction::forgetUpload($this);

        parent::unmountAction($cancelParentActions);
    }
}
