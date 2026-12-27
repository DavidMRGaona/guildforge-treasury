<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * What can be done to the fiscal years with `treasury.manage`: open the first one (a page of its
 * own, which asks what there was), open the next one and delete the last one, opened by mistake.
 * The service checks everything again; a refusal is a notice, never an error page.
 */
final class FiscalYearActions
{
    public const string OPEN_NEXT = 'openNextYear';

    public const string CLOSING = 'closing';

    public static function openFirst(): CreateAction
    {
        return CreateAction::make()
            ->label(self::text('open_first.label'))
            ->icon('heroicon-o-play');
    }

    public static function openNext(): Action
    {
        return Action::make(self::OPEN_NEXT)
            ->label(self::text('open_next.label'))
            ->icon('heroicon-o-forward')
            ->authorize(static fn (): bool => Gate::allows('create', TreasuryFiscalYearModel::class))
            ->visible(static fn (): bool => self::years()->hasYears())
            ->disabled(static fn (): bool => self::years()->nextRefusal() instanceof FiscalYearRefusal)
            ->tooltip(static function (): ?string {
                $refusal = self::years()->nextRefusal();

                return $refusal instanceof FiscalYearRefusal ? self::refusal($refusal) : null;
            })
            ->requiresConfirmation()
            ->modalHeading(static fn (): string => self::text('open_next.heading', ['label' => self::years()->next()->label ?? '']))
            ->modalDescription(static function (): ?string {
                $next = self::years()->next();

                return $next instanceof FiscalYear
                    ? self::text('open_next.description', ['from' => $next->startsOn->format('d/m/Y'), 'to' => $next->endsOn->format('d/m/Y')])
                    : null;
            })
            ->modalSubmitActionLabel(self::text('open_next.submit'))
            ->action(static function (Action $action): void {
                $actor = auth()->id();

                try {
                    $year = self::years()->openNext(is_string($actor) ? $actor : null);
                } catch (FiscalYearRefusedException $refused) {
                    Notification::make()->danger()->title(self::refusal($refused->reason))->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title(self::text('open_next.done', ['label' => $year->label]))->send();
            });
    }

    /**
     * «Preparar el cierre», or «Ver las cuentas» once it is closed
     */
    public static function closing(): Action
    {
        return Action::make(self::CLOSING)
            ->label(static fn (TreasuryFiscalYearModel $record): string => TreasuryTexts::text($record->isOpen() ? 'closing.prepare' : 'closing.see'))
            ->icon('heroicon-o-scale')
            ->authorize(static fn (TreasuryFiscalYearModel $record): bool => Gate::allows('view', $record))
            ->url(static fn (TreasuryFiscalYearModel $record): string => FiscalYearResource::getUrl('closing', ['record' => $record->id]));
    }

    public static function delete(): DeleteAction
    {
        return ConfirmedDeletion::configure(DeleteAction::make(), static function (string $id): ?string {
            try {
                $actor = auth()->id();
                self::years()->delete($id, is_string($actor) ? $actor : null);
            } catch (FiscalYearRefusedException $refused) {
                return self::refusal($refused->reason);
            } catch (FiscalYearNotFoundException) {
                // Deleted meanwhile: what was asked is done
            }

            return null;
        })
            ->hidden(static fn (TreasuryFiscalYearModel $record): bool => self::cannotBeDeleted($record->id))
            ->modalHeading(static fn (TreasuryFiscalYearModel $record): string => self::text('delete.heading', ['label' => $record->label]))
            ->modalDescription(static fn (TreasuryFiscalYearModel $record): string => implode(' ', array_filter([
                self::text($record->isFirst() ? 'delete.description_first' : 'delete.description'),
                $record->isFirst() ? self::beforeOfGrants() : null,
                self::automaticIn($record->id),
            ])))
            ->successNotificationTitle(self::text('delete.done'));
    }

    public static function refusal(FiscalYearRefusal $refusal): string
    {
        return self::text('refusals.'.$refusal->value);
    }

    private static function cannotBeDeleted(string $id): bool
    {
        try {
            return self::years()->deletionRefusal($id) instanceof FiscalYearRefusal;
        } catch (FiscalYearNotFoundException) {
            return true;
        }
    }

    /**
     * What is said of the automatic entries that would wait again; nothing without any
     */
    private static function automaticIn(string $id): ?string
    {
        $count = app(EntryRepositoryInterface::class)->countAutomaticIn($id);

        return $count === 0 ? null : trans_choice('treasury::messages.years.delete.automatic', $count);
    }

    /**
     * What is said of the grants with something of before the first year, which goes with it; nothing without any
     */
    private static function beforeOfGrants(): ?string
    {
        $count = count(app(GrantRepositoryInterface::class)->withBefore());

        return $count === 0 ? null : trans_choice('treasury::messages.years.delete.grants', $count);
    }

    private static function years(): FiscalYearServiceInterface
    {
        return app(FiscalYearServiceInterface::class);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('years.'.$key, $replace);
    }
}
