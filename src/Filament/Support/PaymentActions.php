<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Filament\Impersonation\ReadOnlyActions;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Modules\Treasury\Application\DTOs\PaymentPreviewDTO;
use Modules\Treasury\Application\DTOs\PaymentSourceDTO;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;
use Modules\Treasury\Domain\Enums\PaymentRefusal;
use Modules\Treasury\Domain\Exceptions\PaymentNotFoundException;
use Modules\Treasury\Domain\Exceptions\PaymentRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;

/**
 * What is done about the payments of other modules: bringing them in, comparing them again, and
 * looking at one its source lost. The services check everything again; a refusal is a notice.
 */
final class PaymentActions
{
    public const string KEEP = 'keepPayment';

    public const string ANNUL = 'annulPayment';

    public const string REFRESH = 'refreshPayments';

    public const string VOUCHERS = 'paymentVouchers';

    public const string DELETE_VOUCHERS = 'deletePaymentVouchers';

    /**
     * «Traer los cobros de "Cuotas de socios"», told first what will come in
     */
    public static function activate(PaymentSourceDTO $source): Action
    {
        return Action::make(self::activationOf($source->type))
            ->label(self::text('activate.label', ['source' => $source->label]))
            ->icon('heroicon-o-arrow-down-tray')
            ->authorize(self::manages(...))
            ->modalHeading(self::text('activate.heading', ['source' => $source->label]))
            ->modalDescription(static fn (): string => self::text('activate.description', [
                'since' => app(FiscalYearRepositoryInterface::class)->first()?->startsOn->format('d/m/Y') ?? '',
            ]))
            ->fillForm(static function (Action $action) use ($source): array {
                $preview = null;
                // What keeps it from being done is told instead of opening the dialog
                self::attempt($action, static function () use ($source, &$preview): void {
                    $preview = app(PaymentSourcesInterface::class)->preview($source->type);
                });

                return ['preview' => $preview instanceof PaymentPreviewDTO ? implode("\n", self::tellPreview($preview)) : ''];
            })
            ->schema([
                // Told once: worked out again, it would read the whole source at every step of the dialog
                Hidden::make('preview'),
                TextEntry::make('told')
                    ->hiddenLabel()
                    ->state(static fn (Get $get): array => explode("\n", (string) $get('preview')))
                    ->listWithLineBreaks(),
                Callout::make(self::text('activate.duplicates'))->warning(),
                self::confirmation('activate.confirmation'),
            ])
            ->modalSubmitActionLabel(self::text('activate.submit'))
            ->successNotificationTitle(self::text('activate.done'))
            ->action(static function (Action $action) use ($source): void {
                self::attempt($action, static function () use ($source): void {
                    app(PaymentSourcesInterface::class)->activate($source->type, EntryActions::actor());
                });
                $action->success();
            });
    }

    public static function activationOf(string $type): string
    {
        return 'activate_'.str_replace(['.', '-'], '_', $type);
    }

    public static function refresh(): Action
    {
        return Action::make(self::REFRESH)
            ->label(self::text('refresh.label'))
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->authorize(self::manages(...))
            ->successNotificationTitle(self::text('refresh.done'))
            ->action(static function (Action $action): void {
                app(PaymentSourcesInterface::class)->passAll();
                $action->success();
            });
    }

    /**
     * «Conservar»: the money was received
     */
    public static function keep(): Action
    {
        return self::review(self::KEEP, 'keep', 'heroicon-o-check', static fn (PaymentFollowerInterface $payments, string $id) => $payments->keep($id, EntryActions::actor()));
    }

    /**
     * «Anular»: there was no such payment
     */
    public static function annul(): Action
    {
        return self::review(self::ANNUL, 'annul', 'heroicon-o-x-mark', static fn (PaymentFollowerInterface $payments, string $id) => $payments->annul($id, EntryActions::actor()))
            ->color('danger')
            ->successRedirectUrl(static fn (object $livewire): ?string => $livewire instanceof ViewRecord ? TreasuryEntryResource::getUrl() : null);
    }

    /**
     * «Ver justificantes»: those that wait with a payment while no entry says it
     */
    public static function vouchers(): Action
    {
        return ReadOnlyActions::allow(Action::make(self::VOUCHERS)
            ->label(self::text('vouchers.label'))
            ->icon('heroicon-o-paper-clip')
            ->color('gray')
            ->visible(static fn (TreasuryPaymentModel $record): bool => $record->vouchers()->exists())
            ->slideOver()
            ->modalHeading(self::text('vouchers.heading'))
            ->modalDescription(self::text('vouchers.description'))
            ->modalContent(static function (TreasuryPaymentModel $record): View {
                /** @var view-string $view */
                $view = 'treasury::filament.vouchers';

                return view($view, ['vouchers' => $record->vouchers()->get()]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(TreasuryTexts::text('history.close')));
    }

    /**
     * «Borrar justificantes»: all those that wait with a payment, which stays as it is
     */
    public static function deleteVouchers(): Action
    {
        return Action::make(self::DELETE_VOUCHERS)
            ->label(self::text('vouchers.delete.label'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->authorize(self::manages(...))
            // Not closed without a word when they go back to the ledger meanwhile: the service says it
            ->visible(static fn (TreasuryPaymentModel $record, object $livewire): bool => $record->vouchers()->exists() || OpenDialog::isOf($livewire, self::DELETE_VOUCHERS, $record))
            ->modalHeading(self::text('vouchers.delete.heading'))
            ->modalDescription(static fn (TreasuryPaymentModel $record): string => self::choice('vouchers.delete.description', $record->vouchers()->count()))
            ->fillForm(static fn (TreasuryPaymentModel $record): array => ['read' => app(VoucherRepositoryInterface::class)->keptWith($record->id)->fingerprint()])
            ->schema([
                // Those the dialog was opened with: the service refuses to delete others
                Hidden::make('read'),
                self::confirmation('vouchers.delete.confirmation'),
            ])
            ->modalSubmitActionLabel(self::text('vouchers.delete.label'))
            ->successNotificationTitle(self::text('vouchers.delete.done'))
            ->action(static function (Action $action, TreasuryPaymentModel $record, array $data): void {
                self::attempt($action, static function () use ($record, $data): void {
                    app(PaymentFollowerInterface::class)->dropVouchers($record->id, is_string($data['read'] ?? null) ? $data['read'] : '', EntryActions::actor());
                });
                $action->success();
            });
    }

    public static function refusal(PaymentRefusal $refusal): string
    {
        return self::text('refusals.'.$refusal->value);
    }

    public static function manages(): bool
    {
        return Gate::allows('create', TreasuryEntryModel::class);
    }

    /**
     * @param  Closure(PaymentFollowerInterface, string): void  $write
     */
    private static function review(string $name, string $texts, string $icon, Closure $write): Action
    {
        return Action::make($name)
            ->label(self::text('review.'.$texts.'.label'))
            ->icon($icon)
            ->color('gray')
            ->authorize(self::manages(...))
            // Not closed without a word when somebody else looks at it first: the service says it
            ->visible(static fn (TreasuryEntryModel|TreasuryPaymentModel $record, object $livewire): bool => self::isToReview($record) || OpenDialog::isOf($livewire, $name, $record))
            ->modalHeading(self::text('review.'.$texts.'.heading'))
            ->modalDescription(self::text('review.'.$texts.'.description'))
            ->schema([self::confirmation('review.'.$texts.'.confirmation')])
            ->modalSubmitActionLabel(self::text('review.'.$texts.'.label'))
            ->successNotificationTitle(self::text('review.'.$texts.'.done'))
            ->action(static function (Action $action, TreasuryEntryModel|TreasuryPaymentModel $record) use ($write): void {
                self::attempt($action, static function () use ($record, $write): void {
                    $write(app(PaymentFollowerInterface::class), $record instanceof TreasuryPaymentModel ? $record->id : (string) $record->payment_id);
                });

                if ($record instanceof TreasuryEntryModel) {
                    $record->unsetRelation('payment');
                }

                $action->success();
            });
    }

    /**
     * Its source lost it and nobody has looked at it: the entry in force says so, never one that
     * undoes another nor one undone
     */
    public static function isToReview(TreasuryEntryModel|TreasuryPaymentModel $record): bool
    {
        return $record instanceof TreasuryPaymentModel
            ? $record->unavailable_since !== null
            : $record->payment?->unavailable_since !== null && $record->reverses_entry_id === null && $record->reversals()->doesntExist();
    }

    private static function confirmation(string $label): Component
    {
        return Checkbox::make('confirmation')
            ->label(self::text($label))
            ->accepted()
            ->required();
    }

    /**
     * @return list<string>
     */
    private static function tellPreview(PaymentPreviewDTO $preview): array
    {
        $names = app(AccountRepositoryInterface::class)->names();
        $lines = [self::choice('activate.count', $preview->count, ['total' => TreasuryTexts::money($preview->total)])];

        foreach ($preview->accounts as $id => $of) {
            $lines[] = self::text('activate.account', ['name' => $names[$id] ?? '', 'count' => (string) $of['count'], 'total' => TreasuryTexts::money($of['total'])]);
        }

        return array_values(array_filter([
            ...$lines,
            $preview->waiting > 0 ? self::choice('activate.waiting', $preview->waiting) : null,
            $preview->rejected > 0 ? self::choice('activate.rejected', $preview->rejected) : null,
            $preview->isWhole ? null : self::text('activate.more'),
            self::text('activate.currency'),
        ]));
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
        } catch (PaymentRefusedException $refused) {
            EntryActions::tell(self::refusal($refused->reason));
            $action->halt();
        } catch (PaymentNotFoundException) {
            EntryActions::tell(self::text('gone'));
            $action->halt();
        }
    }

    /**
     * @param  array<string, string>  $replace
     */
    public static function choice(string $key, int $count, array $replace = []): string
    {
        return trans_choice('treasury::messages.payments.'.$key, $count, $replace);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('payments.'.$key, $replace);
    }
}
