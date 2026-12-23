<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * Deleting cannot be undone: a dialog with a box to tick, and the module's service does it. When
 * the service refuses, a notice says why.
 */
final class ConfirmedDeletion
{
    /**
     * @param  Closure(string, string): ?string  $delete  the service's deletion, given the record's id and
     *                                                    what $read said of it; why it was refused, or
     *                                                    null when it is done
     * @param  (Closure(string): string)|null  $read  tells how the record was when the dialog was opened,
     *                                                for a service that refuses one changed since
     */
    public static function configure(DeleteAction $action, Closure $delete, ?Closure $read = null): DeleteAction
    {
        return $action
            ->schema([
                Hidden::make('read')
                    ->default(static fn (Model $record): string => $read instanceof Closure ? $read((string) $record->getKey()) : ''),
                Checkbox::make('confirmation')
                    ->label(TreasuryTexts::text('common.delete_confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->using(static function (DeleteAction $action, Model $record, array $data) use ($delete): bool {
                $refused = $delete((string) $record->getKey(), is_string($data['read'] ?? null) ? $data['read'] : '');

                if ($refused === null) {
                    return true;
                }

                Notification::make()->danger()->title($refused)->persistent()->send();
                $action->halt();

                return false;
            });
    }
}
