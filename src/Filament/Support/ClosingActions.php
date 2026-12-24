<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * What is done with the accounts of a year on their page: closing it, approving it and reopening it
 * with `treasury.close`, and writing its report with `treasury.manage`. Each dialog carries what it
 * showed, and the service refuses it when that is another thing by then.
 */
final class ClosingActions
{
    public const string CLOSE = 'closeYear';

    public const string APPROVE = 'approveYear';

    public const string REOPEN = 'reopenYear';

    public const string REPORT = 'writeReport';

    /**
     * It may be reopened until the general assembly approves it, so its dialog has no box to tick
     */
    public static function close(): Action
    {
        return Action::make(self::CLOSE)
            ->label(self::text('close.label'))
            ->icon('heroicon-o-lock-closed')
            ->authorize(static fn (TreasuryFiscalYearModel $record): bool => Gate::allows('close', $record))
            ->hidden(static fn (TreasuryFiscalYearModel $record, ViewClosing $livewire): bool => ! $livewire->isReadable() || (! $record->isOpen() && ! OpenDialog::isOf($livewire, self::CLOSE, $record)))
            ->disabled(static fn (TreasuryFiscalYearModel $record): bool => $record->isOpen() && self::refusalOf($record) !== null)
            ->tooltip(static fn (TreasuryFiscalYearModel $record): ?string => self::refusalOf($record))
            ->modalHeading(static fn (TreasuryFiscalYearModel $record): string => self::text('close.heading', ['year' => $record->label]))
            ->modalDescription(self::text('close.description'))
            ->fillForm(static function (ViewClosing $livewire): array {
                $livewire->readAgain();

                return ['read' => $livewire->closing()->fingerprint()];
            })
            ->schema([Hidden::make('read'), self::summary()])
            ->modalSubmitActionLabel(self::text('close.label'))
            ->successNotificationTitle(self::text('close.done'))
            ->action(static function (Action $action, ViewClosing $livewire, TreasuryFiscalYearModel $record, array $data): void {
                self::attempt($action, $livewire, static function () use ($record, $data): void {
                    self::service()->close($record->id, self::readIn($data), EntryActions::actor());
                });
            });
    }

    /**
     * What the general assembly approved: nothing in the year changes again, so there is a box to tick
     */
    public static function approve(): Action
    {
        return Action::make(self::APPROVE)
            ->label(self::text('approve.label'))
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->authorize(static fn (TreasuryFiscalYearModel $record): bool => Gate::allows('close', $record))
            ->hidden(static fn (TreasuryFiscalYearModel $record, ViewClosing $livewire): bool => ! $livewire->isReadable() || ($record->status !== FiscalYearStatus::Closed->value && ! OpenDialog::isOf($livewire, self::APPROVE, $record)))
            ->disabled(static fn (TreasuryFiscalYearModel $record, object $livewire): bool => $record->outdated_since !== null && ! OpenDialog::isOf($livewire, self::APPROVE, $record))
            ->tooltip(static fn (TreasuryFiscalYearModel $record): ?string => $record->outdated_since === null ? null : FiscalYearActions::refusal(FiscalYearRefusal::Outdated))
            ->modalHeading(static fn (TreasuryFiscalYearModel $record): string => self::text('approve.heading', ['year' => $record->label]))
            ->modalDescription(self::text('approve.description'))
            ->fillForm(static function (ViewClosing $livewire): array {
                $livewire->readAgain();

                return ['read' => $livewire->closing()->fingerprint()];
            })
            ->schema([
                Hidden::make('read'),
                self::summary(),
                ...AssemblyFields::make([
                    // Told and let through: whoever closes here may do it after the assembly was held
                    Callout::make(self::text('approve.before_closing'))
                        ->description(static fn (TreasuryFiscalYearModel $record): string => self::text('approve.before_closing_text', ['day' => self::closedOn($record)?->format('d/m/Y') ?? '']))
                        ->danger()
                        // The one of its colour is a cross, as if it were refused
                        ->icon('heroicon-o-exclamation-triangle')
                        ->visible(static fn (Get $get, TreasuryFiscalYearModel $record): bool => ($day = AssemblyFields::day($get(AssemblyFields::DAY))) instanceof DateTimeImmutable
                            && $day->format('Y-m-d') < self::closedOn($record)?->format('Y-m-d')),
                ], from: static fn (TreasuryFiscalYearModel $record): string => $record->ends_on->addDay()->format('Y-m-d')),
                Checkbox::make('confirmation')
                    ->label(self::text('approve.confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('approve.label'))
            ->successNotificationTitle(self::text('approve.done'))
            ->action(static function (Action $action, ViewClosing $livewire, TreasuryFiscalYearModel $record, array $data): void {
                self::attempt($action, $livewire, static function () use ($record, $data): void {
                    [$assemblyOn, $minutes] = AssemblyFields::read($data);
                    self::service()->approve($record->id, $assemblyOn, $minutes, self::readIn($data), EntryActions::actor());
                });
            });
    }

    /**
     * It throws away the copy the assembly was going to see: there is a box to tick
     */
    public static function reopen(): Action
    {
        return Action::make(self::REOPEN)
            ->label(self::text('reopen.label'))
            ->icon('heroicon-o-lock-open')
            ->color('danger')
            ->authorize(static fn (TreasuryFiscalYearModel $record): bool => Gate::allows('close', $record))
            ->hidden(static fn (TreasuryFiscalYearModel $record, object $livewire): bool => $record->status !== FiscalYearStatus::Closed->value && ! OpenDialog::isOf($livewire, self::REOPEN, $record))
            ->modalHeading(static fn (TreasuryFiscalYearModel $record): string => self::text('reopen.heading', ['year' => $record->label]))
            ->modalDescription(self::text('reopen.description'))
            ->schema([
                Checkbox::make('confirmation')
                    ->label(self::text('reopen.confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('reopen.label'))
            ->successNotificationTitle(self::text('reopen.done'))
            ->action(static function (Action $action, ViewClosing $livewire, TreasuryFiscalYearModel $record): void {
                self::attempt($action, $livewire, static function () use ($record): void {
                    self::service()->reopen($record->id, EntryActions::actor());
                });
            });
    }

    /**
     * «Escribir la memoria», until the general assembly approves the accounts
     */
    public static function report(): Action
    {
        return Action::make(self::REPORT)
            ->label(self::text('report.label'))
            ->icon('heroicon-o-document-text')
            ->color('gray')
            ->authorize(static fn (TreasuryFiscalYearModel $record): bool => Gate::allows('report', $record))
            ->hidden(static fn (TreasuryFiscalYearModel $record, ViewClosing $livewire): bool => ! $livewire->isReadable() || ($record->status === FiscalYearStatus::Approved->value && ! OpenDialog::isOf($livewire, self::REPORT, $record)))
            ->slideOver()
            ->modalHeading(self::text('report.heading'))
            ->modalDescription(self::text('report.description'))
            ->fillForm(static function (ViewClosing $livewire): array {
                $livewire->readAgain();
                $report = $livewire->closing()->report;

                return [
                    'read' => $report->fingerprint(),
                    'text' => $report->text,
                    'inventory' => $report->inventoryValue instanceof Money ? MoneyInput::write($report->inventoryValue) : null,
                    'reference' => $report->inventoryReference,
                ];
            })
            ->schema([
                Hidden::make('read'),
                Textarea::make('text')
                    ->label(self::text('report.text'))
                    ->helperText(self::text('report.text_helper'))
                    ->rows(16)
                    ->maxLength(AnnualReport::TEXT_MAX_LENGTH),
                MoneyInput::make('inventory', notNegative: true)
                    ->label(self::text('report.inventory'))
                    ->helperText(self::text('report.inventory_helper')),
                TextInput::make('reference')
                    ->label(self::text('report.reference'))
                    ->helperText(self::text('report.reference_helper'))
                    ->maxLength(AnnualReport::REFERENCE_MAX_LENGTH)
                    ->rule(static fn (Get $get): string => blank($get('inventory')) ? 'prohibited' : 'nullable')
                    ->validationMessages(['prohibited' => self::text('report.reference_of_nothing')]),
            ])
            ->modalSubmitActionLabel(self::text('report.submit'))
            ->successNotificationTitle(self::text('report.done'))
            ->action(static function (Action $action, ViewClosing $livewire, TreasuryFiscalYearModel $record, array $data): void {
                self::attempt($action, $livewire, static function () use ($record, $data): void {
                    $text = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;
                    self::service()->saveReport($record->id, new AnnualReport($text('text'), MoneyInput::read($data['inventory'] ?? null), $text('reference')), self::readIn($data), EntryActions::actor());
                });
            });
    }

    public static function refusalOf(TreasuryFiscalYearModel $year): ?string
    {
        try {
            $refusal = self::service()->closingRefusal($year->id);
        } catch (FiscalYearNotFoundException) {
            return TreasuryTexts::text('budgets.year_gone');
        }

        return $refusal instanceof FiscalYearRefusal ? FiscalYearActions::refusal($refusal) : null;
    }

    /**
     * The day it was closed, as people see it
     */
    private static function closedOn(TreasuryFiscalYearModel $year): ?DateTimeInterface
    {
        $closedAt = $year->annualAccounts?->closed_at;

        return $closedAt === null ? null : app(TimezoneServiceInterface::class)->toDisplay($closedAt);
    }

    /**
     * The figures the dialog is about
     */
    private static function summary(): View
    {
        /** @var view-string $view */
        $view = 'treasury::filament.budget-table';

        return View::make($view)->viewData(static fn (ViewClosing $livewire): array => ['table' => ClosingTables::summary($livewire->closing()->accounts)]);
    }

    /**
     * What the service refuses is a notice, and stops the action. Either way the page is read again.
     *
     * @param  Closure(): void  $write
     */
    private static function attempt(Action $action, ViewClosing $livewire, Closure $write): void
    {
        $refused = null;

        try {
            $write();
        } catch (FiscalYearRefusedException $exception) {
            $refused = FiscalYearActions::refusal($exception->reason);
        } catch (FiscalYearNotFoundException) {
            $refused = TreasuryTexts::text('budgets.year_gone');
        } catch (AnnualAccountsUnavailableException) {
            $refused = self::text('unreadable.title');
        } catch (InvalidArgumentException) {
            // The fields refuse it first; what slips past them is still no error page
            $refused = TreasuryTexts::text('validation.not_saved');
        }

        $livewire->readAgain();

        if ($refused === null) {
            $action->success();

            return;
        }

        EntryActions::tell($refused);
        $action->halt();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function readIn(array $data): string
    {
        return is_string($data['read'] ?? null) ? $data['read'] : '';
    }

    private static function service(): ClosingServiceInterface
    {
        return app(ClosingServiceInterface::class);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('closing.'.$key, $replace);
    }
}
