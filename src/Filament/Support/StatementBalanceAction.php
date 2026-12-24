<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use DateTimeImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\BalanceCheckDataDTO;
use Modules\Treasury\Application\DTOs\StatementStandingDTO;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Application\Services\StatementStandingsInterface;
use Modules\Treasury\Domain\Enums\BalanceCheckRefusal;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckRefusedException;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ListStatementLines;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;

/**
 * «Comparar el saldo»: what the bank ended its last statement with, beside the ledger, and keeping
 * it as one more check of the balance of the account
 */
final class StatementBalanceAction
{
    public const string NAME = 'compareBalance';

    public static function make(): Action
    {
        $figure = static fn (string $name, \Closure $state): TextEntry => TextEntry::make($name)
            ->label(StatementTexts::text('balance.'.$name))
            ->visible(static fn (Get $get, ListStatementLines $livewire): bool => self::standingIn($get, $livewire) instanceof StatementStandingDTO)
            ->state(static function (Get $get, ListStatementLines $livewire) use ($state): ?string {
                $standing = self::standingIn($get, $livewire);

                return $standing instanceof StatementStandingDTO ? $state($standing) : null;
            });

        return Action::make(self::NAME)
            ->label(StatementTexts::text('balance.label'))
            ->icon('heroicon-o-scale')
            ->color('gray')
            ->authorize(static fn (): bool => Gate::allows('create', TreasuryBalanceCheckModel::class))
            ->visible(static fn (): bool => self::accounts() !== [])
            ->modalHeading(StatementTexts::text('balance.heading'))
            ->modalDescription(StatementTexts::text('balance.description'))
            ->fillForm(static function (): array {
                $accounts = array_keys(self::accounts());
                $accountId = count($accounts) === 1 ? $accounts[0] : null;

                return ['account_id' => $accountId, 'seen' => self::seenOf($accountId)];
            })
            ->schema([
                // What was on the screen: the service refuses to keep something else
                Hidden::make('seen'),
                Select::make('account_id')
                    ->label(StatementTexts::text('fields.account'))
                    ->options(self::accounts(...))
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(static function (Set $set, mixed $state): void {
                        $set('seen', self::seenOf($state));
                    })
                    ->required(),
                $figure('on', static fn (StatementStandingDTO $standing): string => $standing->on->format('d/m/Y')),
                $figure('bank', static fn (StatementStandingDTO $standing): string => TreasuryTexts::money($standing->bank)),
                $figure('book', static fn (StatementStandingDTO $standing): string => TreasuryTexts::money($standing->book)),
                $figure('difference', static fn (StatementStandingDTO $standing): string => BalanceCheckActions::tellDifference($standing->difference()))
                    ->color(static fn (Get $get, ListStatementLines $livewire): string => self::standingIn($get, $livewire)?->difference()->cents === 0 ? 'success' : 'warning'),
                $figure('pending', static fn (StatementStandingDTO $standing): string => $standing->pending === 0
                    ? StatementTexts::text('balance.none_pending')
                    : StatementTexts::choice('balance.pending_lines', $standing->pending, ['amount' => TreasuryTexts::signedMoney($standing->pendingSum)])),
                Callout::make(static fn (Get $get, ListStatementLines $livewire): string => StatementTexts::text(self::standingIn($get, $livewire)?->isExplained() === true ? 'balance.explained' : 'balance.unexplained'))
                    ->info()
                    ->visible(static fn (Get $get, ListStatementLines $livewire): bool => ! in_array(self::standingIn($get, $livewire)?->difference()->cents, [null, 0], true)),
            ])
            ->modalSubmitActionLabel(StatementTexts::text('balance.submit'))
            ->action(static function (Action $action, ListStatementLines $livewire, array $data): void {
                self::save($action, $livewire, $data);
            });
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function save(Action $action, ListStatementLines $livewire, array $data): void
    {
        $standing = self::standingOf($data['account_id'] ?? null);

        try {
            if (! $standing instanceof StatementStandingDTO) {
                throw new InvalidArgumentException('Nothing to compare');
            }

            if (($data['seen'] ?? null) !== self::seen($standing)) {
                throw BalanceCheckRefusedException::because(BalanceCheckRefusal::LedgerChanged);
            }

            app(BalanceCheckServiceInterface::class)->check(new BalanceCheckDataDTO(
                $standing->accountId,
                $standing->on,
                $standing->bank,
                StatementTexts::text('balance.note', ['from' => self::day($standing->from), 'to' => self::day($standing->on)]),
            ), $standing->book, EntryActions::actor());
        } catch (BalanceCheckRefusedException $refused) {
            $last = array_key_last($livewire->mountedActions ?? []);

            if ($last !== null) {
                // The dialog stays open with what there is now
                $livewire->mountedActions[$last]['data']['seen'] = self::seenOf($data['account_id'] ?? null);
            }

            self::refused($action, BalanceCheckActions::refusal($refused->reason));
        } catch (AccountNotFoundException) {
            self::refused($action, TreasuryTexts::text('accounts.gone'));
        } catch (InvalidArgumentException) {
            self::refused($action, TreasuryTexts::text('validation.not_saved'));
        }

        Notification::make()->success()->title(StatementTexts::text('balance.done'))->send();
    }

    private static function refused(Action $action, string $why): void
    {
        EntryActions::tell($why);
        $action->halt();
    }

    private static function seenOf(mixed $accountId): ?string
    {
        $standing = self::standingOf($accountId);

        return $standing instanceof StatementStandingDTO ? self::seen($standing) : null;
    }

    /**
     * What is compared, as it was read
     */
    private static function seen(StatementStandingDTO $standing): string
    {
        return implode('|', [$standing->on->format('Y-m-d'), $standing->bank->cents, $standing->book->cents]);
    }

    private static function standingIn(Get $get, ListStatementLines $livewire): ?StatementStandingDTO
    {
        $accountId = $get('account_id');

        return is_string($accountId) && $accountId !== '' ? $livewire->standingOf($accountId) : null;
    }

    private static function standingOf(mixed $accountId): ?StatementStandingDTO
    {
        return is_string($accountId) && $accountId !== '' ? app(StatementStandingsInterface::class)->of($accountId) : null;
    }

    /**
     * Those with a statement that says its final balance
     *
     * @return array<string, string>
     */
    private static function accounts(): array
    {
        /** @var array<string, string> $accounts */
        $accounts = TreasuryAccountModel::query()
            ->whereHas('statementImports', static fn ($imports) => $imports->whereNotNull('closing_cents'))
            ->orderBy('sort')
            ->pluck('name', 'id')
            ->all();

        return $accounts;
    }

    private static function day(DateTimeImmutable $day): string
    {
        return $day->format('d/m/Y');
    }
}
