<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Deleting cannot be undone: a dialog with a box to tick, and the module's service does it. When
 * the service refuses, a notice says why.
 */
final class ConfirmedDeletion
{
    /**
     * @param  Closure(string): ?string  $delete  the service's deletion, given the record's id;
     *                                            why it was refused, or null when it is done
     */
    public static function configure(DeleteAction $action, Closure $delete): DeleteAction
    {
        return $action
            ->schema([
                Checkbox::make('confirmation')
                    ->label(TreasuryTexts::text('common.delete_confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->using(static function (DeleteAction $action, Model $record) use ($delete): bool {
                $refused = $delete((string) $record->getKey());

                if ($refused === null) {
                    return true;
                }

                Notification::make()->danger()->title($refused)->persistent()->send();
                $action->halt();

                return false;
            });
    }
}
