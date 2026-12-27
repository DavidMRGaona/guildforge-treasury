<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\WriteOffDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Entities\WriteOff;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingRefusal;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\PendingNotFoundException;
use Modules\Treasury\Domain\Exceptions\PendingRefusedException;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryWriteOffModel;
use WeakMap;

/**
 * What is done to something pending: saying which entries settle it, giving it up and undoing that,
 * and deleting it. The services check everything again; a refusal is a notice.
 */
final class PendingActions
{
    public const string SETTLE = 'settle';

    public const string WRITE_OFF = 'writeOff';

    public const string UNDO_WRITE_OFF = 'undoWriteOff';

    /** Entries offered at once, the oldest first */
    private const int OFFERED = 100;

    /**
     * «Vincular entradas»: those already in the ledger that collected or paid it, several at once
     */
    public static function settle(): Action
    {
        return Action::make(self::SETTLE)
            ->label(self::text('link.label'))
            ->icon('heroicon-o-link')
            ->authorize('settle')
            ->hidden(static fn (TreasuryPendingModel $record, object $livewire): bool => ! $record->left()->isPositive() && ! OpenDialog::isOf($livewire, self::SETTLE, $record))
            ->modalHeading(self::text('link.heading'))
            ->modalDescription(self::text('link.description'))
            ->fillForm(static fn (TreasuryPendingModel $record): array => [
                // What each was worth when it was opened: the service refuses one changed since
                'read' => json_encode(self::entries($record)->pluck('amount_cents', 'id')->all()),
                'entries' => [],
            ])
            ->schema([
                Hidden::make('read'),
                TextEntry::make('left')
                    ->label(self::text('fields.left'))
                    ->state(static fn (TreasuryPendingModel $record): string => TreasuryTexts::money($record->left())),
                Callout::make(self::text('link.none'))
                    ->info()
                    ->visible(static fn (TreasuryPendingModel $record): bool => self::entries($record)->isEmpty()),
                CheckboxList::make('entries')
                    ->label(self::text('link.entries'))
                    ->helperText(static fn (TreasuryPendingModel $record): ?string => self::all($record)->count() > self::OFFERED ? self::text('link.oldest', ['count' => (string) self::OFFERED]) : null)
                    ->options(static fn (TreasuryPendingModel $record): array => self::entries($record)->mapWithKeys(static fn (TreasuryEntryModel $entry): array => [
                        $entry->id => self::optionOf($entry),
                    ])->all())
                    ->descriptions(static fn (TreasuryPendingModel $record): array => self::entries($record)->mapWithKeys(static fn (TreasuryEntryModel $entry): array => [$entry->id => $entry->category->name ?? ''])->all())
                    ->searchable()
                    ->bulkToggleable()
                    ->visible(static fn (TreasuryPendingModel $record): bool => self::entries($record)->isNotEmpty())
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('link.submit'))
            ->modalSubmitAction(static fn (Action $action, TreasuryPendingModel $record): Action|false => self::entries($record)->isEmpty() ? false : $action)
            ->action(static function (Action $action, TreasuryPendingModel $record, array $data): void {
                $read = json_decode(is_string($data['read'] ?? null) ? $data['read'] : '', true);
                $amounts = [];

                foreach (is_array($data['entries'] ?? null) ? $data['entries'] : [] as $id) {
                    $cents = is_string($id) && is_array($read) ? $read[$id] ?? null : null;
                    $amounts[(string) $id] = Money::fromCents(is_int($cents) ? $cents : 0);
                }

                if ($amounts === []) {
                    // The list is not even there once the last one of it is gone
                    if (is_array($read) && $read !== []) {
                        EntryActions::tell(self::text('link.changed_meanwhile'));
                    }

                    $action->halt();
                }

                try {
                    app(EntryServiceInterface::class)->settlePending($record->id, $amounts, EntryActions::actor());
                } catch (EntryRefusedException $refused) {
                    EntryActions::tell(match ($refused->reason) {
                        EntryRefusal::ChangedMeanwhile => self::text('link.changed_meanwhile'),
                        EntryRefusal::PendingSettled => self::text('link.too_many'),
                        EntryRefusal::RepaysNothingLeft => self::nothingLeftFor(self::entries($record)->firstWhere('id', $refused->entryId)),
                        default => EntryActions::refusal($refused->reason),
                    });
                    $action->halt();
                } catch (EntryNotFoundException) {
                    EntryActions::tell(self::text('link.changed_meanwhile'));
                    $action->halt();
                }

                unset(self::found()[$record]);
                Notification::make()->success()->title(trans_choice('treasury::messages.pendings.link.done', count($amounts), ['count' => count($amounts)]))->send();
                $record->refresh();
            });
    }

    /**
     * «Dar de baja»: what will never be collected or paid
     */
    public static function writeOff(): Action
    {
        return Action::make(self::WRITE_OFF)
            ->label(self::text('write_off.label'))
            ->icon('heroicon-o-archive-box-x-mark')
            ->color('gray')
            ->authorize('settle')
            ->hidden(static fn (TreasuryPendingModel $record, object $livewire): bool => ! $record->left()->isPositive() && ! OpenDialog::isOf($livewire, self::WRITE_OFF, $record))
            ->modalHeading(static fn (TreasuryPendingModel $record): string => self::text('write_off.heading', ['concept' => $record->concept]))
            ->modalDescription(static fn (TreasuryPendingModel $record): string => self::text('write_off.description_'.$record->direction))
            ->fillForm(static function (Action $action, TreasuryPendingModel $record): array {
                $years = self::years($record);

                if ($years === []) {
                    // Told instead of opening the dialog, which could not be sent
                    EntryActions::tell(self::refusal(PendingRefusal::WriteOffYear));
                    $action->halt();
                }

                return ['left' => (string) $record->left()->cents, 'fiscal_year_id' => array_key_first($years)];
            })
            ->schema([
                // What was left when it was opened: the service refuses to give up something else
                Hidden::make('left'),
                TextEntry::make('amount')
                    ->label(self::text('write_off.amount'))
                    ->state(static fn (TreasuryPendingModel $record): string => TreasuryTexts::money($record->left())),
                Select::make('fiscal_year_id')
                    ->label(self::text('write_off.year'))
                    ->options(static fn (TreasuryPendingModel $record): array => self::years($record))
                    ->native(false)
                    ->selectablePlaceholder(false)
                    ->required(),
                Select::make('category_id')
                    ->label(self::text('fields.category'))
                    ->options(static fn (TreasuryPendingModel $record): array => PendingForm::categories(PendingDirection::from($record->direction)->writtenOffTo()))
                    ->native(false)
                    ->searchable()
                    ->required(),
                Textarea::make('reason')
                    ->label(self::text('write_off.reason'))
                    ->helperText(self::text('helpers.concept'))
                    ->rows(3)
                    ->maxLength(WriteOff::REASON_MAX_LENGTH)
                    ->required(),
                Checkbox::make('confirmation')
                    ->label(self::text('write_off.confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('write_off.label'))
            ->successNotificationTitle(self::text('write_off.done'))
            ->action(static function (Action $action, TreasuryPendingModel $record, array $data): void {
                $text = static fn (string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';
                self::run($action, $record, static function () use ($record, $text): void {
                    app(PendingServiceInterface::class)->writeOff(
                        $record->id,
                        new WriteOffDataDTO($text('fiscal_year_id'), $text('category_id'), $text('reason')),
                        Money::fromCents((int) $text('left')),
                        EntryActions::actor(),
                    );
                });
            });
    }

    /**
     * «Deshacer la baja»: the last one, while the year it counted in is open
     */
    public static function undoWriteOff(): Action
    {
        return Action::make(self::UNDO_WRITE_OFF)
            ->label(self::text('undo.label'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->authorize('settle')
            ->hidden(static fn (TreasuryPendingModel $record, object $livewire): bool => ! $record->mayUndoWriteOff() && ! OpenDialog::isOf($livewire, self::UNDO_WRITE_OFF, $record))
            ->modalHeading(self::text('undo.heading'))
            ->modalDescription(static function (TreasuryPendingModel $record): ?string {
                $writeOff = self::lastWriteOff($record);

                return $writeOff instanceof TreasuryWriteOffModel
                    ? self::text('undo.description', ['amount' => TreasuryTexts::money(Money::fromCents($writeOff->amount_cents)), 'year' => $writeOff->fiscalYear->label])
                    : null;
            })
            ->fillForm(static fn (TreasuryPendingModel $record): array => ['id' => self::lastWriteOff($record)?->id])
            // Which one it was when it was opened, whatever has been done since
            ->schema([Hidden::make('id')])
            ->modalSubmitActionLabel(self::text('undo.label'))
            ->successNotificationTitle(self::text('undo.done'))
            ->action(static function (Action $action, TreasuryPendingModel $record, array $data): void {
                self::run($action, $record, static function () use ($data): void {
                    app(PendingServiceInterface::class)->undoWriteOff(is_string($data['id'] ?? null) ? $data['id'] : '', EntryActions::actor());
                });
            });
    }

    /**
     * Hidden once something was settled or given up of it; the service checks again
     */
    public static function delete(): DeleteAction
    {
        return ConfirmedDeletion::configure(DeleteAction::make(), static function (string $id, string $read): ?string {
            try {
                app(PendingServiceInterface::class)->delete($id, $read, EntryActions::actor());
            } catch (PendingRefusedException $refused) {
                return self::refusal($refused->reason);
            } catch (PendingNotFoundException) {
                // Deleted meanwhile: what was asked is done
            }

            return null;
        }, static function (string $id): string {
            $pending = app(PendingRepositoryInterface::class)->find($id);

            return $pending instanceof PendingItem ? $pending->fingerprint() : '';
        })
            ->hidden(static fn (TreasuryPendingModel $record, object $livewire): bool => ! $record->mayBeDeleted() && ! OpenDialog::isOf($livewire, 'delete', $record))
            ->modalDescription(self::text('delete_description'));
    }

    public static function refusal(PendingRefusal $refusal): string
    {
        return self::text('refusals.'.$refusal->value);
    }

    /**
     * The field of the form a refusal is about; null when it is about all of it
     */
    public static function fieldOf(PendingRefusal $refusal): ?string
    {
        return match ($refusal) {
            PendingRefusal::CategoryUnavailable, PendingRefusal::GrantsCategory, PendingRefusal::RepaidGrantsCategory => 'category_id',
            PendingRefusal::ActivityUnavailable => 'activity_id',
            PendingRefusal::SettledMore => 'amount',
            // The grant is not always in sight, nor the year, and nothing may be refused without a word
            PendingRefusal::GrantUnavailable, PendingRefusal::YearNotOpen, PendingRefusal::OfOpening, PendingRefusal::InUse,
            PendingRefusal::NothingLeft, PendingRefusal::WriteOffYear, PendingRefusal::ChangedMeanwhile => null,
        };
    }

    /**
     * @param  Closure(): void  $write
     */
    private static function run(Action $action, TreasuryPendingModel $record, Closure $write): void
    {
        try {
            $write();
        } catch (PendingRefusedException $refused) {
            EntryActions::tell(self::refusal($refused->reason));
            $action->halt();
        } catch (PendingNotFoundException) {
            EntryActions::tell(self::text('undo.gone'));
            $action->halt();
        } catch (InvalidArgumentException) {
            EntryActions::tell(TreasuryTexts::text('validation.not_saved'));
            $action->halt();
        }

        $record->refresh();
        $action->success();
    }

    /**
     * The open years it may be given up in
     *
     * @return array<string, string>
     */
    private static function years(TreasuryPendingModel $record): array
    {
        return array_column(array_map(static fn (FiscalYear $year): array => [$year->id, $year->label], app(PendingServiceInterface::class)->writeOffYears($record->id)), 1, 0);
    }

    private static function lastWriteOff(TreasuryPendingModel $record): ?TreasuryWriteOffModel
    {
        return TreasuryWriteOffModel::query()
            ->with('fiscalYear')
            ->where('pending_id', $record->id)
            ->whereHas('fiscalYear', static fn (Builder $years): Builder => $years->where('status', FiscalYearStatus::Open->value))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * «01/02/2026 · Devolución · 100,00 €»
     */
    private static function optionOf(TreasuryEntryModel $entry): string
    {
        return $entry->occurred_on->format('d/m/Y').' · '.$entry->concept.' · '.TreasuryTexts::money(Money::fromCents($entry->amount_cents));
    }

    /**
     * Which of the chosen ones settles nothing, once those before it have settled all that was left of its grant
     */
    private static function nothingLeftFor(?TreasuryEntryModel $entry): string
    {
        return $entry instanceof TreasuryEntryModel
            ? self::text('link.nothing_left', ['entry' => self::optionOf($entry)])
            : EntryActions::refusal(EntryRefusal::RepaysNothingLeft);
    }

    /**
     * Those offered at once, the oldest first
     *
     * @return Collection<int, TreasuryEntryModel>
     */
    private static function entries(TreasuryPendingModel $pending): Collection
    {
        return self::all($pending)->take(self::OFFERED);
    }

    /**
     * One more than are offered, to tell that there are more. Asked once for the dialog, however many
     * of its fields need them.
     *
     * @return Collection<int, TreasuryEntryModel>
     */
    private static function all(TreasuryPendingModel $pending): Collection
    {
        return self::found()[$pending] ??= self::offered($pending)->with('category')->orderBy('occurred_on')->orderBy('id')->limit(self::OFFERED + 1)->get();
    }

    /**
     * @return WeakMap<TreasuryPendingModel, Collection<int, TreasuryEntryModel>>
     */
    private static function found(): WeakMap
    {
        /** @var WeakMap<TreasuryPendingModel, Collection<int, TreasuryEntryModel>> $found */
        static $found = new WeakMap;

        return $found;
    }

    /**
     * The entries that may settle it: those of its kind in the open years after its own that settle
     * nothing yet and are not money that came in of a grant. What gives it back settles only what the
     * opening had, and of one grant alone
     *
     * @return Builder<TreasuryEntryModel>
     */
    private static function offered(TreasuryPendingModel $pending): Builder
    {
        return TreasuryEntryModel::query()
            ->where('kind', PendingDirection::from($pending->direction)->settledBy()->value)
            ->whereIn('fiscal_year_id', array_keys(self::years($pending)))
            ->whereNull('reverses_entry_id')
            ->whereNull('settles_pending_id')
            ->where(static fn (Builder $query): Builder => $query
                ->whereDoesntHave('grantShares', static fn (Builder $shares): Builder => $shares->where('kind', '!=', GrantShareKind::Spent->value))
                ->when($pending->isOfOpening(), static fn (Builder $query): Builder => $query->orWhere(static fn (Builder $query): Builder => $query
                    ->has('grantShares', '=', 1)
                    ->whereHas('grantShares', static fn (Builder $shares): Builder => $shares->where('kind', GrantShareKind::Repaid->value)))));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('pendings.'.$key, $replace);
    }
}
