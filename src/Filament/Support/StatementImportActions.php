<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Actions\DeleteAction;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;

/**
 * «Deshacer la importación»: all of it or nothing, once somebody has read what goes
 */
final class StatementImportActions
{
    public static function undo(): DeleteAction
    {
        return ConfirmedDeletion::configure(
            DeleteAction::make(),
            static function (string $id, string $read): ?string {
                try {
                    self::imports()->undo($id, $read, EntryActions::actor());
                } catch (StatementRefusedException $refused) {
                    return StatementTexts::refusal($refused->reason, $refused->name);
                } catch (StatementNotFoundException) {
                    // Undone meanwhile: what was asked is done
                }

                return null;
            },
            static fn (string $id): string => self::imports()->undoing($id)->fingerprint,
        )
            ->label(StatementTexts::text('undo.label'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->modalHeading(StatementTexts::text('undo.heading'))
            ->modalDescription(static fn (TreasuryStatementImportModel $record): string => self::told($record->id))
            ->modalSubmitActionLabel(StatementTexts::text('undo.label'))
            ->successNotificationTitle(StatementTexts::text('undo.done'));
    }

    private static function told(string $id): string
    {
        try {
            $undoing = self::imports()->undoing($id);
        } catch (StatementNotFoundException) {
            return '';
        }

        return implode(' ', array_filter([
            StatementTexts::choice('undo.lines', $undoing->lines),
            $undoing->discarded === 0 ? null : StatementTexts::choice('undo.discarded', $undoing->discarded),
            $undoing->matched === 0 ? null : StatementTexts::choice('undo.matched', $undoing->matched),
            $undoing->entered === 0 ? null : StatementTexts::choice('undo.entered', $undoing->entered),
            $undoing->back === 0 ? null : StatementTexts::choice('undo.back', $undoing->back),
            StatementTexts::text('undo.later'),
        ]));
    }

    private static function imports(): StatementImportServiceInterface
    {
        return app(StatementImportServiceInterface::class);
    }
}
