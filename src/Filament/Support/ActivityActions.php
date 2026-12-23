<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\ActivityRefusedException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;

/**
 * What is done to an activity already there. The service checks everything again; a refusal is a
 * notice.
 */
final class ActivityActions
{
    public const string ARCHIVE = 'archive';

    public const string RECOVER = 'recover';

    public static function archive(): Action
    {
        return self::archiving(self::ARCHIVE, 'heroicon-o-archive-box-arrow-down', static fn (ActivityServiceInterface $activities, string $id) => $activities->archive($id, EntryActions::actor()))
            ->hidden(static fn (TreasuryActivityModel $record, object $livewire): bool => $record->isArchived() && ! OpenDialog::isOf($livewire, self::ARCHIVE, $record));
    }

    public static function recover(): Action
    {
        return self::archiving(self::RECOVER, 'heroicon-o-arrow-uturn-left', static fn (ActivityServiceInterface $activities, string $id) => $activities->recover($id, EntryActions::actor()))
            ->hidden(static fn (TreasuryActivityModel $record, object $livewire): bool => ! $record->isArchived() && ! OpenDialog::isOf($livewire, self::RECOVER, $record));
    }

    /**
     * Hidden once it has been used; the service checks again
     */
    public static function delete(): DeleteAction
    {
        return ConfirmedDeletion::configure(DeleteAction::make(), static function (string $id): ?string {
            try {
                app(ActivityServiceInterface::class)->delete($id, EntryActions::actor());
            } catch (ActivityRefusedException $refused) {
                return self::refusal($refused->reason);
            } catch (ActivityNotFoundException) {
                // Deleted meanwhile: what was asked is done
            }

            return null;
        })
            ->hidden(static fn (TreasuryActivityModel $record, object $livewire): bool => ! $record->mayBeDeleted() && ! OpenDialog::isOf($livewire, 'delete', $record))
            ->modalDescription(self::text('delete_description'));
    }

    public static function refusal(ActivityRefusal $refusal): string
    {
        return self::text('refusals.'.$refusal->value);
    }

    /**
     * @param  Closure(ActivityServiceInterface, string): void  $write
     */
    private static function archiving(string $name, string $icon, Closure $write): Action
    {
        return Action::make($name)
            ->label(self::text($name.'.label'))
            ->icon($icon)
            ->color('gray')
            ->authorize('archive')
            ->requiresConfirmation()
            ->modalHeading(self::text($name.'.heading'))
            ->modalDescription(self::text($name.'.description'))
            ->modalSubmitActionLabel(self::text($name.'.label'))
            ->successNotificationTitle(self::text($name.'.done'))
            ->action(static function (Action $action, TreasuryActivityModel $record) use ($write): void {
                try {
                    $write(app(ActivityServiceInterface::class), $record->id);
                } catch (ActivityRefusedException $refused) {
                    EntryActions::tell(self::refusal($refused->reason));
                    $action->halt();
                } catch (ActivityNotFoundException) {
                    EntryActions::tell(self::text('gone'));
                    $action->halt();
                }

                $record->refresh();
                $action->success();
            });
    }

    private static function text(string $key): string
    {
        return TreasuryTexts::text('activities.'.$key);
    }
}
