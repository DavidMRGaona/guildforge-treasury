<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\StatementCandidateDTO;
use Modules\Treasury\Application\DTOs\StatementUnmatchDTO;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\StatementNotFoundException;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\SettledPending;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ListStatementLines;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementMatchModel;

/**
 * The lines of the bank with the ledger: which entries they are, writing one from them, and undoing
 * it. The service checks everything again; a refusal is a notice.
 */
final class StatementMatchActions
{
    public const string MATCH = 'matchLine';

    public const string ENTER = 'enterLine';

    public const string UNDO = 'undoLine';

    public const string ACCEPT_MANY = 'acceptSuggested';

    public const string ENTER_MANY = 'enterLines';

    /**
     * «Emparejar con el libro»
     */
    public static function match(): Action
    {
        return Action::make(self::MATCH)
            ->label(StatementTexts::text('match.label'))
            ->icon('heroicon-o-link')
            ->color('gray')
            ->authorize('update')
            ->visible(self::waits(self::MATCH))
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(StatementTexts::text('match.heading'))
            ->modalDescription(StatementTexts::text('match.description'))
            ->fillForm(static function (TreasuryStatementLineModel $record): array {
                $own = array_values($record->matches->pluck('entry_id')->all());
                $suggested = $own === [] ? self::service()->suggestions([$record->id])[$record->id] : [];

                return ['entries' => count($suggested) === 1 ? [$suggested[0]->entryId] : $own];
            })
            ->schema([
                self::line(),
                CheckboxList::make('entries')
                    ->label(StatementTexts::text('match.entries'))
                    ->helperText(StatementTexts::text('match.entries_help'))
                    ->options(static fn (ListStatementLines $livewire, TreasuryStatementLineModel $record): array => self::options($livewire->offeredFor($record)))
                    ->searchable()
                    ->live()
                    ->required(),
                TextEntry::make('sum')
                    ->label(StatementTexts::text('match.sum'))
                    ->state(static fn (Get $get, ListStatementLines $livewire, TreasuryStatementLineModel $record): string => self::tellSum(self::sumOf($get('entries'), $livewire->offeredFor($record)), $record))
                    ->color(static fn (Get $get, ListStatementLines $livewire, TreasuryStatementLineModel $record): string => self::sumOf($get('entries'), $livewire->offeredFor($record))->cents === $record->amount_cents ? 'success' : 'warning'),
            ])
            ->modalSubmitActionLabel(StatementTexts::text('match.submit'))
            ->successNotificationTitle(StatementTexts::text('match.done'))
            ->action(static function (Action $action, TreasuryStatementLineModel $record, array $data): void {
                self::attempt($action, static function () use ($record, $data): void {
                    self::service()->match($record->id, self::strings($data['entries'] ?? null), EntryActions::actor());
                });
                $action->success();
            });
    }

    /**
     * «Apuntar en el libro»
     */
    public static function enter(): Action
    {
        return Action::make(self::ENTER)
            ->label(StatementTexts::text('enter.label'))
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->authorize('update')
            ->visible(self::waits(self::ENTER))
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(StatementTexts::text('enter.heading'))
            ->modalDescription(StatementTexts::text('enter.description'))
            ->fillForm(static function (Action $action, TreasuryStatementLineModel $record): array {
                $said = null;
                self::attempt($action, static function () use ($record, &$said): void {
                    $said = self::service()->lastTime($record->id);
                });

                return StatementEntryForm::fill($record, isOne: true, said: $said);
            })
            ->schema([
                self::line(),
                // Written twice is what this has to keep from happening
                Callout::make(StatementTexts::text('enter.similar'))
                    ->description(static fn (ListStatementLines $livewire, TreasuryStatementLineModel $record): string => implode(' / ', array_map(self::told(...), $livewire->suggestedFor($record))))
                    ->warning()
                    ->visible(static fn (ListStatementLines $livewire, TreasuryStatementLineModel $record): bool => $livewire->suggestedFor($record) !== []),
                Callout::make(StatementTexts::text('enter.had'))
                    ->description(static fn (TreasuryStatementLineModel $record): string => implode(' / ', $record->matches->map(static fn (TreasuryStatementMatchModel $match): string => TreasuryEntryResource::summary($match->entry))->all()))
                    ->warning()
                    ->visible(static fn (TreasuryStatementLineModel $record): bool => $record->matches->isNotEmpty()),
                StatementEntryForm::fields(isOne: true),
            ])
            ->modalSubmitActionLabel(StatementTexts::text('enter.submit'))
            ->successNotificationTitle(StatementTexts::text('enter.done'))
            ->action(static function (Action $action, ListStatementLines $livewire, TreasuryStatementLineModel $record, array $data): void {
                self::attempt($action, static function () use ($record, $data): void {
                    $entry = self::service()->enter($record->id, StatementEntryForm::read($data), EntryActions::actor());
                    Shortfalls::warnAbout($entry);
                    SettleFields::warnAbout($entry, $data);
                });
                $livewire->lookAgain();
                $action->success();
            });
    }

    /**
     * «Deshacer»: the line waits again. With a box to tick when an entry of the ledger goes.
     */
    public static function undo(): Action
    {
        return Action::make(self::UNDO)
            ->label(StatementTexts::text('unmatch.label'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->authorize('update')
            ->visible(static fn (ListStatementLines $livewire, TreasuryStatementLineModel $record): bool => ($record->matches->isNotEmpty() && $livewire->isOpen($record)) || OpenDialog::isOf($livewire, self::UNDO, $record))
            ->modalHeading(StatementTexts::text('unmatch.heading'))
            ->modalDescription(static fn (TreasuryStatementLineModel $record): string => self::tellUndoing($record))
            ->fillForm(static function (Action $action, TreasuryStatementLineModel $record): array {
                $undoing = null;
                self::attempt($action, static function () use ($record, &$undoing): void {
                    $undoing = self::service()->undoing($record->id);
                });

                return ['read' => $undoing instanceof StatementUnmatchDTO ? $undoing->fingerprint : '', 'deletes' => $undoing instanceof StatementUnmatchDTO && $undoing->entered instanceof Entry];
            })
            ->schema([
                Hidden::make('read'),
                Hidden::make('deletes')->dehydrated(false),
                Checkbox::make('confirmation')
                    ->label(StatementTexts::text('unmatch.confirmation'))
                    ->visible(static fn (Get $get): bool => (bool) $get('deletes'))
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel(StatementTexts::text('unmatch.label'))
            ->successNotificationTitle(StatementTexts::text('unmatch.done'))
            ->action(static function (Action $action, TreasuryStatementLineModel $record, array $data): void {
                self::attempt($action, static function () use ($record, $data): void {
                    // The box is hidden by what the browser says: here it is asked again
                    if (self::service()->undoing($record->id)->entered instanceof Entry && ($data['confirmation'] ?? null) !== true) {
                        throw new InvalidArgumentException('Deleting an entry is confirmed');
                    }

                    self::service()->undo($record->id, is_string($data['read'] ?? null) ? $data['read'] : '', EntryActions::actor());
                });
                $action->success();
            });
    }

    /**
     * «Aceptar las sugerencias» of those ticked with a single one
     */
    public static function acceptMany(): BulkAction
    {
        return BulkAction::make(self::ACCEPT_MANY)
            ->label(StatementTexts::text('accept.label'))
            ->icon('heroicon-o-link')
            ->color('gray')
            ->authorize(self::isAllowed(...))
            ->requiresConfirmation()
            ->modalHeading(StatementTexts::text('accept.heading'))
            ->modalDescription(StatementTexts::text('accept.description'))
            ->modalSubmitActionLabel(StatementTexts::text('accept.label'))
            ->action(static function (BulkAction $action, Collection $records): void {
                self::attempt($action, static function () use ($records): void {
                    self::tellHowMany('accept.done', self::service()->matchSuggested(self::ids($records), EntryActions::actor()));
                });
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * «Apuntar en el libro» of several, all of them alike
     */
    public static function enterMany(): BulkAction
    {
        return BulkAction::make(self::ENTER_MANY)
            ->label(StatementTexts::text('enter.label'))
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->authorize(self::isAllowed(...))
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(StatementTexts::text('enter_many.heading'))
            ->modalDescription(static function (Collection $records): string {
                $inDoubt = count(self::service()->inDoubt(self::ids($records)));

                return implode(' ', array_filter([
                    StatementTexts::choice('enter_many.description', $records->count(), ['amount' => TreasuryTexts::signedMoney(Money::fromCents((int) $records->sum('amount_cents')))]),
                    $inDoubt === 0 ? null : StatementTexts::choice('enter_many.in_doubt', $inDoubt),
                    TreasuryPendingModel::query()->outstanding()->exists() ? StatementTexts::text('enter_many.pendings') : null,
                ]));
            })
            ->fillForm(static function (BulkAction $action, Collection $records): array {
                // Told before anybody writes anything: what may be said depends on which way the money goes
                self::attempt($action, static function () use ($records): void {
                    $ways = $records->groupBy(static fn (Model $line): string => $line->getAttribute('amount_cents') > 0 ? 'in' : 'out');

                    if ($ways->count() > 1 || $records->count() > StatementMatchServiceInterface::AT_ONCE) {
                        throw StatementRefusedException::because($ways->count() > 1 ? StatementRefusal::BothWays : StatementRefusal::TooMany);
                    }
                });
                $first = $records->first();

                return $first instanceof TreasuryStatementLineModel ? StatementEntryForm::fill($first, isOne: false) : [];
            })
            ->schema([StatementEntryForm::fields(isOne: false)])
            ->modalSubmitActionLabel(StatementTexts::text('enter.submit'))
            ->action(static function (BulkAction $action, Collection $records, array $data): void {
                self::attempt($action, static function () use ($records, $data): void {
                    $entered = self::service()->enterMany(self::ids($records), StatementEntryForm::read($data), EntryActions::actor());
                    self::tellHowMany('enter_many.done', $entered, 'enter_many.left', $records->count() - $entered);
                });
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * «10/03/2026 · Cuota 2026 · +30,00 €»
     */
    public static function told(StatementCandidateDTO $candidate): string
    {
        return implode(' · ', [$candidate->on->format('d/m/Y'), $candidate->concept, TreasuryTexts::signedMoney($candidate->effect)]);
    }

    /**
     * What the bank says, in sight while it is dealt with
     */
    private static function line(): TextEntry
    {
        return TextEntry::make('line')
            ->label(StatementTexts::text('match.line'))
            ->state(static fn (TreasuryStatementLineModel $record): string => implode(' · ', [
                $record->occurred_on->format('d/m/Y'), $record->account->name, $record->text ?? StatementTexts::text('no_text'), TreasuryTexts::signedMoney(Money::fromCents($record->amount_cents)),
            ]))
            ->extraAttributes(['style' => 'overflow-wrap: anywhere']);
    }

    /**
     * Whether a line can be dealt with; not hidden while its dialog is open, so the service says why
     *
     * @return Closure(ListStatementLines, TreasuryStatementLineModel): bool
     */
    private static function waits(string $name): Closure
    {
        return static fn (ListStatementLines $livewire, TreasuryStatementLineModel $record): bool => (! $record->isDiscarded() && ! $record->isSettled() && $livewire->isOpen($record))
            || OpenDialog::isOf($livewire, $name, $record);
    }

    /**
     * @param  list<StatementCandidateDTO>  $offered
     * @return array<string, string>
     */
    private static function options(array $offered): array
    {
        $options = [];

        foreach ($offered as $candidate) {
            $options[$candidate->entryId] = self::told($candidate);
        }

        return $options;
    }

    private static function tellSum(Money $sum, TreasuryStatementLineModel $line): string
    {
        $left = Money::fromCents($line->amount_cents)->minus($sum);

        return $left->cents === 0
            ? StatementTexts::text('match.adds_up', ['sum' => TreasuryTexts::signedMoney($sum)])
            : StatementTexts::text('match.is_off', ['sum' => TreasuryTexts::signedMoney($sum), 'left' => TreasuryTexts::signedMoney($left)]);
    }

    /**
     * @param  list<StatementCandidateDTO>  $offered
     */
    private static function sumOf(mixed $chosen, array $offered): Money
    {
        $chosen = self::strings($chosen);

        return Money::sum(array_map(
            static fn (StatementCandidateDTO $candidate): Money => $candidate->effect,
            array_filter($offered, static fn (StatementCandidateDTO $candidate): bool => in_array($candidate->entryId, $chosen, true)),
        ));
    }

    private static function tellUndoing(TreasuryStatementLineModel $line): string
    {
        try {
            $undoing = self::service()->undoing($line->id);
        } catch (StatementNotFoundException) {
            return '';
        }

        if (! $undoing->entered instanceof Entry) {
            return StatementTexts::text('unmatch.stays');
        }

        return implode(' ', array_filter([
            StatementTexts::text('unmatch.deletes', ['entry' => $undoing->entered->occurredOn->format('d/m/Y').' · '.$undoing->entered->concept]),
            $undoing->vouchers === 0 ? null : StatementTexts::choice('unmatch.vouchers', $undoing->vouchers),
            $undoing->isElsewhere ? StatementTexts::text('unmatch.elsewhere') : null,
            $undoing->entered->settles instanceof SettledPending ? TreasuryTexts::text('entries.delete_settles_description') : null,
        ]));
    }

    /**
     * @param  string|null  $leftKey  what is said of those left as they were, if any
     */
    private static function tellHowMany(string $key, int $count, ?string $leftKey = null, int $left = 0): void
    {
        $notice = Notification::make()
            ->title(StatementTexts::choice($key, $count))
            ->body($leftKey === null || $left === 0 ? null : StatementTexts::choice($leftKey, $left));
        ($count === 0 || $left > 0 ? $notice->warning()->persistent() : $notice->success())->send();
    }

    /**
     * What the service refuses is a notice, and stops the action
     *
     * @param  Closure(): void  $ask
     */
    private static function attempt(Action $action, Closure $ask): void
    {
        try {
            $ask();
        } catch (StatementRefusedException $refused) {
            EntryActions::tell(StatementTexts::refusal($refused->reason, $refused->name));
            $action->halt();
        } catch (EntryRefusedException $refused) {
            EntryActions::tell(EntryActions::refusal($refused->reason));
            $action->halt();
        } catch (StatementNotFoundException) {
            EntryActions::tell(StatementTexts::text('gone'));
            $action->halt();
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them, as a line with no text nor concept, is no error page
            EntryActions::tell(StatementTexts::text('enter.not_valid'));
            $action->halt();
        }
    }

    /**
     * @param  Collection<int, TreasuryStatementLineModel>  $records
     * @return list<string>
     */
    private static function ids(Collection $records): array
    {
        return array_values($records->map(static fn (TreasuryStatementLineModel $line): string => $line->id)->all());
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    private static function isAllowed(): bool
    {
        return Gate::allows('viewAny', TreasuryStatementLineModel::class);
    }

    private static function service(): StatementMatchServiceInterface
    {
        return app(StatementMatchServiceInterface::class);
    }
}
