<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\DTOs\ReversalOptionsDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;

/**
 * What is done to an entry already there: its vouchers, its reversal once its year is approved, and
 * deleting it while it is open. The services check everything again; a refusal is a notice.
 */
final class EntryActions
{
    public const string VOUCHERS = 'vouchers';

    public const string REVERSE = 'reverse';

    public static function vouchers(): Action
    {
        return Action::make(self::VOUCHERS)
            ->label(TreasuryTexts::text('vouchers.title'))
            ->icon('heroicon-o-paper-clip')
            ->color('gray')
            ->authorize('changeVouchers')
            ->slideOver()
            ->modalHeading(TreasuryTexts::text('vouchers.title'))
            ->modalDescription(TreasuryTexts::text('vouchers.description'))
            ->fillForm(static function (TreasuryEntryModel $record): array {
                $vouchers = app(VoucherServiceInterface::class)->of($record->id);

                return ['read' => $vouchers->fingerprint(), VoucherFields::NAME => VoucherFields::fill($vouchers)];
            })
            ->schema([
                // The ones the form was filled with: the service refuses to save over others
                Hidden::make('read'),
                VoucherFields::repeater(),
                VoucherFields::confirmation(),
            ])
            ->modalSubmitActionLabel(TreasuryTexts::text('vouchers.save'))
            ->successNotificationTitle(TreasuryTexts::text('vouchers.saved'))
            ->action(static function (Action $action, TreasuryEntryModel $record, array $data, Page $livewire): void {
                self::run($action, static function () use ($record, $data, $livewire): void {
                    $service = app(VoucherServiceInterface::class);
                    $stored = $service->of($record->id);
                    $read = is_string($data['read'] ?? null) ? $data['read'] : '';

                    $path = 'mountedActions.'.array_key_last($livewire->mountedActions ?? []).'.data.'.VoucherFields::NAME;

                    try {
                        if (! hash_equals($stored->fingerprint(), $read)) {
                            // The service would say so too, once every file was sent to the store
                            throw EntryRefusedException::because(EntryRefusal::ChangedMeanwhile);
                        }

                        VoucherFields::storing($livewire, $path, $data, $stored, static function (VoucherList $vouchers) use ($service, $record, $read): void {
                            $service->save($record->id, $vouchers, $read, self::actor());
                        });
                    } catch (EntryRefusedException $refused) {
                        // The dialog has to be opened again, so what was uploaded in this one is of no use
                        VoucherFields::forgetUploads($livewire, $path);

                        throw $refused;
                    }
                }, TreasuryTexts::text('vouchers.changed_meanwhile'));
                // Its page may have read them before they were saved, and shows them again now
                $record->unsetRelation('vouchers');
            });
    }

    /**
     * «Contraasiento»: the entry of an approved year stays, and another undoes it in the open one
     */
    public static function reverse(): Action
    {
        return Action::make(self::REVERSE)
            ->label(self::text('reversal.label'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->authorize('reverse')
            ->modalHeading(self::text('reversal.heading'))
            ->modalDescription(self::text('reversal.description'))
            ->fillForm(static function (Action $action, TreasuryEntryModel $record): array {
                $options = null;
                // What keeps it from being undone is told instead of opening the dialog. Never by switching
                // the button off: with the dialog open already, it would be closed without a word
                self::attempt($action, static function () use ($record, &$options): void {
                    $entries = app(EntryServiceInterface::class);
                    $refusal = $entries->reversalRefusal($record->id);

                    if ($refusal instanceof EntryRefusal) {
                        throw EntryRefusedException::because($refusal);
                    }

                    $options = $entries->reversalOptions($record->id);
                });

                return [
                    'left' => (string) $options?->left->cents,
                    'occurred_on' => $options?->to->format('Y-m-d'),
                    'amount' => $options instanceof ReversalOptionsDTO ? MoneyInput::write($options->left) : null,
                    GrantShareFields::NAME => GrantShareFields::fill($options->grants ?? new GrantShareList),
                    'concept' => Str::limit(self::text('reversal.concept', ['concept' => $record->concept]), Entry::CONCEPT_MAX_LENGTH - 1, '…'),
                ];
            })
            ->schema([
                // What was left when it was opened: the service refuses to undo the same part twice
                Hidden::make('left'),

                Callout::make(self::text('reversal.settles'))
                    ->info()
                    ->visible(static fn (TreasuryEntryModel $record): bool => $record->settles_pending_id !== null),
                TextEntry::make('of')
                    ->label(self::text('reversal.of'))
                    ->state(static fn (TreasuryEntryModel $record): string => $record->occurred_on->format('d/m/Y').' · '.$record->concept.' · '.TreasuryTexts::money(Money::fromCents($record->amount_cents))),

                DatePicker::make('occurred_on')
                    ->label(self::text('fields.occurred_on'))
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->minDate(static fn (TreasuryEntryModel $record): ?string => app(EntryServiceInterface::class)->reversalOptions($record->id)?->from->format('Y-m-d'))
                    ->maxDate(static fn (TreasuryEntryModel $record): ?string => app(EntryServiceInterface::class)->reversalOptions($record->id)?->to->format('Y-m-d'))
                    ->required(),

                MoneyInput::make('amount', positive: true, maxCents: Entry::MAX_CENTS)
                    ->label(self::text('fields.amount'))
                    ->helperText(self::text('reversal.amount'))
                    ->live(onBlur: true)
                    ->afterStateUpdated(static function (Set $set, TreasuryEntryModel $record, mixed $state): void {
                        $amount = MoneyInput::read($state);
                        $options = app(EntryServiceInterface::class)->reversalOptions($record->id);
                        if ($amount instanceof Money && $options instanceof ReversalOptionsDTO) {
                            $set(GrantShareFields::NAME, GrantShareFields::proposed($options, $amount));
                        }
                    })
                    ->required(),
                GrantShareFields::undone(),

                TextInput::make('concept')
                    ->label(self::text('fields.concept'))
                    ->maxLength(Entry::CONCEPT_MAX_LENGTH)
                    ->required(),

                Textarea::make('notes')
                    ->label(self::text('reversal.why'))
                    ->rows(3)
                    ->maxLength(Entry::NOTES_MAX_LENGTH)
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('reversal.submit'))
            ->successNotificationTitle(self::text('reversal.done'))
            ->action(static function (Action $action, TreasuryEntryModel $record, array $data): void {
                self::run($action, static function () use ($record, $data): void {
                    $text = static fn (string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';

                    Shortfalls::warnAbout(app(EntryServiceInterface::class)->reverse($record->id, new ReversalDataDTO(
                        VoucherFields::day($text('occurred_on')) ?? throw new InvalidArgumentException('A reversal has a day'),
                        MoneyInput::read($data['amount'] ?? null) ?? throw new InvalidArgumentException('Not an amount'),
                        $text('concept'),
                        $text('notes'),
                        array_key_exists(GrantShareFields::NAME, $data) ? GrantShareFields::read($data, EntryKind::from($record->kind)) : null,
                    ), Money::fromCents((int) $text('left')), self::actor()));
                }, self::text('reversal.changed_meanwhile'));
                $record->unsetRelation('reversals');
            });
    }

    public static function delete(): DeleteAction
    {
        return ConfirmedDeletion::configure(DeleteAction::make(), static function (string $id, string $read): ?string {
            try {
                app(EntryServiceInterface::class)->delete($id, $read, self::actor());
            } catch (EntryRefusedException $refused) {
                return $refused->reason === EntryRefusal::ChangedMeanwhile ? self::text('delete_changed_meanwhile') : self::refusal($refused->reason);
            } catch (EntryNotFoundException) {
                // Deleted meanwhile: what was asked is done
            }

            return null;
        }, static fn (string $id): string => app(EntryRepositoryInterface::class)->find($id)?->fingerprint() ?? '')
            ->modalDescription(static fn (TreasuryEntryModel $record): string => implode(' ', array_filter([
                $record->grantShares->isEmpty()
                    ? self::text('delete_description')
                    : self::text('delete_shared_description', ['grants' => implode(', ', GrantShareFields::told($record))]),
                $record->statementMatches->isEmpty() ? null : self::text('delete_matched_description'),
                $record->settles_pending_id === null ? null : self::text('delete_settles_description'),
            ])));
    }

    public static function refusal(EntryRefusal $refusal): string
    {
        $isTooLate = $refusal === EntryRefusal::RepaysNotItsOwn && app(FiscalYearRepositoryInterface::class)->first()?->status === FiscalYearStatus::Approved;

        return self::text('refusals.'.$refusal->value.($isTooLate ? '_approved' : ''));
    }

    /**
     * The field of the form a refusal is about; null when it is about the whole entry
     */
    public static function fieldOf(EntryRefusal $refusal): ?string
    {
        return match ($refusal) {
            EntryRefusal::FutureDate, EntryRefusal::NoFiscalYear, EntryRefusal::YearClosed, EntryRefusal::YearApproved, EntryRefusal::NotInOldestOpenYear => 'occurred_on',
            EntryRefusal::AccountUnavailable => 'account_id',
            EntryRefusal::CategoryUnavailable, EntryRefusal::AutomaticInGrants => 'category_id',
            EntryRefusal::ActivityUnavailable => 'activity_id',
            EntryRefusal::ReversedTooMuch, EntryRefusal::SharedTooMuch => 'amount',
            // The shares are not always in sight, and nothing may be refused without a word
            EntryRefusal::GrantUnavailable, EntryRefusal::GrantCategory, EntryRefusal::UndoneShares, EntryRefusal::TooManyGrants,
            // Nor is what it settles
            EntryRefusal::PendingUnavailable, EntryRefusal::PendingNotYet, EntryRefusal::PendingSettled, EntryRefusal::SettlesAndShares, EntryRefusal::RepaysNotItsOwn, EntryRefusal::SettlesOfGrant,
            EntryRefusal::ChangedMeanwhile, EntryRefusal::Forgotten, EntryRefusal::Matched, EntryRefusal::FollowsItsSource, EntryRefusal::NotApproved, EntryRefusal::IsReversal, EntryRefusal::NothingLeft => null,
        };
    }

    public static function tell(string $message): void
    {
        Notification::make()->danger()->title($message)->persistent()->send();
    }

    /**
     * Who does it
     */
    public static function actor(): ?string
    {
        $actor = auth()->id();

        return is_string($actor) ? $actor : null;
    }

    /**
     * @param  Closure(): void  $write
     * @param  string|null  $changedMeanwhile  what is said when it is refused because of that
     */
    private static function run(Action $action, Closure $write, ?string $changedMeanwhile = null): void
    {
        self::attempt($action, $write, $changedMeanwhile);
        $action->success();
    }

    /**
     * What the service refuses is a notice, and stops the action
     *
     * @param  Closure(): void  $ask
     */
    private static function attempt(Action $action, Closure $ask, ?string $changedMeanwhile = null): void
    {
        try {
            $ask();
        } catch (EntryRefusedException $refused) {
            self::tell($refused->reason === EntryRefusal::ChangedMeanwhile && $changedMeanwhile !== null ? $changedMeanwhile : self::refusal($refused->reason));
            $action->halt();
        } catch (EntryNotFoundException) {
            self::tell(self::text('gone'));
            $action->halt();
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            self::tell(TreasuryTexts::text('validation.not_saved'));
            $action->halt();
        }
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('entries.'.$key, $replace);
    }
}
