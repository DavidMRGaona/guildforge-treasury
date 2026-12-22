<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\BalanceCheckDataDTO;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\BalanceCheckRefusal;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckNotFoundException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;

/**
 * «Comprobar saldo» and what goes with it. The service checks everything again; a refusal is a
 * notice, given when the dialog is opened if it is known by then.
 */
final class BalanceCheckActions
{
    public const string CHECK = 'checkBalance';

    public const string LIST = 'balanceChecks';

    public const string ENTRIES = 'entriesOfCheck';

    /**
     * For an account
     */
    public static function check(): Action
    {
        return Action::make(self::CHECK)
            ->label(self::text('check.label'))
            ->icon('heroicon-o-scale')
            ->authorize(static fn (): bool => Gate::allows('create', TreasuryBalanceCheckModel::class))
            ->modalHeading(static fn (TreasuryAccountModel $record): string => self::text('check.heading', ['name' => $record->name]))
            ->modalDescription(self::text('check.description'))
            ->fillForm(static function (Action $action, TreasuryAccountModel $record): array {
                self::attempt($action, static function () use ($record): void {
                    self::refuse(self::checks()->refusal($record->id));
                });

                return ['checked_on' => self::checks()->days()?->to->format('Y-m-d')];
            })
            ->schema([
                // What the ledger said when it was compared: the service refuses to save over something else
                Hidden::make('seen'),

                DatePicker::make('checked_on')
                    ->label(self::text('fields.checked_on'))
                    ->helperText(self::text('helpers.checked_on'))
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->minDate(static fn (): ?string => self::checks()->days()?->from->format('Y-m-d'))
                    ->maxDate(static fn (): ?string => self::checks()->days()?->to->format('Y-m-d'))
                    ->live()
                    ->afterStateUpdated(self::compare(...))
                    ->required(),

                MoneyInput::make('real')
                    ->label(self::text('fields.real'))
                    ->helperText(static fn (TreasuryAccountModel $record): string => self::text('helpers.real.'.($record->type === AccountType::Cash->value ? 'cash' : 'bank')))
                    ->live(onBlur: true)
                    ->afterStateUpdated(self::compare(...))
                    ->rule(static fn (TreasuryAccountModel $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if ($record->type === AccountType::Cash->value && MoneyInput::read($value)?->isNegative() === true) {
                            $fail(self::refusal(BalanceCheckRefusal::CashBelowZero));
                        }
                    })
                    ->required(),

                // Only once what there is has been written, so nobody counts towards a figure
                TextEntry::make('book')
                    ->label(self::text('fields.book'))
                    ->visible(static fn (Get $get): bool => self::seen($get('seen')) instanceof Money)
                    ->state(static fn (Get $get): string => TreasuryTexts::money(self::seen($get('seen')) ?? Money::zero())),

                TextEntry::make('difference')
                    ->label(self::text('fields.difference'))
                    ->visible(static fn (Get $get): bool => self::differenceIn($get) instanceof Money)
                    ->state(static fn (Get $get): string => self::tellDifference(self::differenceIn($get) ?? Money::zero()))
                    ->color(static fn (Get $get): string => self::differenceIn($get)?->cents === 0 ? 'success' : 'warning'),

                Textarea::make('note')
                    ->label(self::text('fields.note'))
                    ->helperText(self::text('helpers.note'))
                    ->rows(2)
                    ->maxLength(BalanceCheck::NOTE_MAX_LENGTH),
            ])
            ->modalSubmitActionLabel(self::text('check.submit'))
            ->action(static function (Action $action, Page $livewire, TreasuryAccountModel $record, array $data): void {
                self::attempt(
                    $action,
                    static function () use ($record, $data): void {
                        self::tellSaved(self::checks()->check(new BalanceCheckDataDTO(
                            $record->id,
                            self::day($data['checked_on'] ?? null) ?? throw new InvalidArgumentException('A check has a day'),
                            MoneyInput::read($data['real'] ?? null) ?? throw new InvalidArgumentException('Not an amount'),
                            is_string($data['note'] ?? null) ? $data['note'] : null,
                        ), self::seen($data['seen'] ?? null) ?? throw BalanceCheckRefusedException::because(BalanceCheckRefusal::LedgerChanged), EntryActions::actor()));
                    },
                    // The dialog stays open with what the ledger says now
                    static function () use ($livewire, $record, $data): void {
                        $last = array_key_last($livewire->mountedActions ?? []);

                        if ($last !== null) {
                            $livewire->mountedActions[$last]['data']['seen'] = self::bookOn($record->id, $data['checked_on'] ?? null, $data['real'] ?? null);
                        }
                    },
                );
            });
    }

    /**
     * To the checks of an account
     */
    public static function list(): Action
    {
        return Action::make(self::LIST)
            ->label(self::text('navigation'))
            ->icon('heroicon-o-clipboard-document-check')
            ->color('gray')
            ->authorize(static fn (): bool => Gate::allows('viewAny', TreasuryBalanceCheckModel::class))
            ->url(static fn (TreasuryAccountModel $record): string => TreasuryAccountResource::getUrl('checks', ['record' => $record]));
    }

    /**
     * To the entries where the difference of a check may be
     */
    public static function entries(): Action
    {
        return Action::make(self::ENTRIES)
            ->label(self::text('entries'))
            ->icon('heroicon-o-banknotes')
            ->color('gray')
            ->url(static fn (TreasuryBalanceCheckModel $record): string => self::ledgerUrl($record->account_id, $record->fiscal_year_id));
    }

    public static function delete(): DeleteAction
    {
        return ConfirmedDeletion::configure(DeleteAction::make(), static function (string $id): ?string {
            try {
                self::checks()->delete($id, EntryActions::actor());
            } catch (BalanceCheckRefusedException $refused) {
                return self::refusal($refused->reason);
            } catch (BalanceCheckNotFoundException) {
                // Deleted meanwhile: what was asked is done
            }

            return null;
        })
            // Told instead of opening the dialog. Never by hiding the button: with the dialog open
            // already, it would be closed without a word
            ->fillForm(static function (DeleteAction $action, TreasuryBalanceCheckModel $record): array {
                self::attempt($action, static function () use ($record): void {
                    self::refuse(self::checks()->deletionRefusal($record->id));
                });

                return [];
            })
            ->modalDescription(self::text('delete_description'));
    }

    public static function refusal(BalanceCheckRefusal $refusal): string
    {
        return self::text('refusals.'.$refusal->value);
    }

    /**
     * «Hay 3,50 € menos que en el libro»
     */
    public static function tellDifference(Money $difference): string
    {
        return match (true) {
            $difference->cents === 0 => self::text('differences.none'),
            $difference->isPositive() => self::text('differences.more', ['amount' => TreasuryTexts::money($difference)]),
            default => self::text('differences.less', ['amount' => TreasuryTexts::money(Money::zero()->minus($difference))]),
        };
    }

    private static function tellSaved(BalanceCheck $check): void
    {
        $difference = $check->difference();

        if ($difference->cents === 0) {
            Notification::make()->success()->title(self::text('check.squares'))->send();

            return;
        }

        Notification::make()
            ->warning()
            ->title(self::text('check.differs', ['difference' => self::tellDifference($difference)]))
            ->body(self::text('check.what_now'))
            ->actions([Action::make('entries')->label(self::text('entries'))->url(self::ledgerUrl($check->accountId, $check->fiscalYearId))])
            ->persistent()
            ->send();
    }

    /**
     * The ledger with the entries of an account in a fiscal year
     */
    private static function ledgerUrl(string $accountId, string $fiscalYearId): string
    {
        return TreasuryEntryResource::getUrl('index', ['filters' => ['account' => ['value' => $accountId], 'fiscal_year_id' => ['value' => $fiscalYearId]]]);
    }

    private static function compare(Get $get, Set $set, TreasuryAccountModel $record): void
    {
        $set('seen', self::bookOn($record->id, $get('checked_on'), $get('real')));
    }

    /**
     * What the ledger says, in cents, once there is a day and an amount to compare it with
     */
    private static function bookOn(string $accountId, mixed $day, mixed $real): ?string
    {
        try {
            $on = self::day($day);

            return $on instanceof \DateTimeImmutable && MoneyInput::read($real) instanceof Money
                ? (string) self::checks()->book($accountId, $on)->cents
                : null;
        } catch (InvalidArgumentException|AccountNotFoundException) {
            // Said when it is saved
            return null;
        }
    }

    private static function differenceIn(Get $get): ?Money
    {
        $seen = self::seen($get('seen'));

        return $seen instanceof Money ? MoneyInput::read($get('real'))?->minus($seen) : null;
    }

    private static function seen(mixed $cents): ?Money
    {
        return (is_string($cents) && preg_match('/^-?\d{1,18}$/D', $cents) === 1) || is_int($cents) ? Money::fromCents((int) $cents) : null;
    }

    private static function day(mixed $value): ?\DateTimeImmutable
    {
        return VoucherFields::day(is_string($value) && $value !== '' ? $value : null);
    }

    /**
     * What the service refuses is a notice, and stops the action
     *
     * @param  Closure(): void  $ask
     * @param  Closure(): void|null  $whenLedgerChanged
     */
    private static function attempt(Action $action, Closure $ask, ?Closure $whenLedgerChanged = null): void
    {
        try {
            $ask();
        } catch (BalanceCheckRefusedException $refused) {
            if ($refused->reason === BalanceCheckRefusal::LedgerChanged && $whenLedgerChanged instanceof Closure) {
                $whenLedgerChanged();
            }

            EntryActions::tell(self::refusal($refused->reason));
            $action->halt();
        } catch (AccountNotFoundException) {
            EntryActions::tell(TreasuryTexts::text('accounts.gone'));
            $action->halt();
        } catch (BalanceCheckNotFoundException) {
            EntryActions::tell(self::text('gone'));
            $action->halt();
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            EntryActions::tell(TreasuryTexts::text('validation.not_saved'));
            $action->halt();
        }
    }

    private static function refuse(?BalanceCheckRefusal $refusal): void
    {
        if ($refusal instanceof BalanceCheckRefusal) {
            throw BalanceCheckRefusedException::because($refusal);
        }
    }

    private static function checks(): BalanceCheckServiceInterface
    {
        return app(BalanceCheckServiceInterface::class);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('checks.'.$key, $replace);
    }
}
