<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

/**
 * What is done to a grant already there. The services check everything again; a refusal is a notice.
 */
final class GrantActions
{
    public const string SPEND = 'spend';

    /** Expenses offered at once, the oldest first */
    private const int OFFERED = 100;

    /**
     * «Imputar gastos»: those of its activity with something still of no grant, several at once
     */
    public static function spend(): Action
    {
        return Action::make(self::SPEND)
            ->label(self::text('spend.label'))
            ->icon('heroicon-o-link')
            ->authorize('update')
            ->hidden(static fn (TreasuryGrantModel $record, object $livewire): bool => ! GrantStatus::from($record->status)->takes(GrantShareKind::Spent) && ! OpenDialog::isOf($livewire, self::SPEND, $record))
            ->modalHeading(self::text('spend.heading'))
            ->modalDescription(self::text('spend.description'))
            ->fillForm(static fn (TreasuryGrantModel $record): array => [
                // What was of none when it was opened: the service refuses to share it twice
                'read' => json_encode(self::expenses($record)->mapWithKeys(static fn (TreasuryEntryModel $entry): array => [$entry->id => self::left($entry)->cents])->all()),
                'entries' => [],
            ])
            ->schema([
                Hidden::make('read'),
                Callout::make(self::text('spend.none'))
                    ->info()
                    ->visible(static fn (TreasuryGrantModel $record): bool => self::expenses($record)->isEmpty()),
                CheckboxList::make('entries')
                    ->label(self::text('spend.entries'))
                    ->helperText(static fn (TreasuryGrantModel $record): ?string => self::offered($record)->count() > self::OFFERED ? self::text('spend.oldest', ['count' => (string) self::OFFERED]) : null)
                    ->options(static fn (TreasuryGrantModel $record): array => self::expenses($record)->mapWithKeys(static fn (TreasuryEntryModel $entry): array => [
                        $entry->id => $entry->occurred_on->format('d/m/Y').' · '.$entry->concept.' · '.TreasuryTexts::money(self::left($entry)),
                    ])->all())
                    ->descriptions(static fn (TreasuryGrantModel $record): array => self::expenses($record)
                        ->filter(static fn (TreasuryEntryModel $entry): bool => $entry->grantShares->isNotEmpty())
                        ->mapWithKeys(static fn (TreasuryEntryModel $entry): array => [$entry->id => self::text('shares.part_of', ['amount' => TreasuryTexts::money(Money::fromCents($entry->amount_cents))])])
                        ->all())
                    ->bulkToggleable()
                    ->visible(static fn (TreasuryGrantModel $record): bool => self::expenses($record)->isNotEmpty())
                    ->required(),
            ])
            ->modalSubmitActionLabel(self::text('spend.submit'))
            ->modalSubmitAction(static fn (Action $action, TreasuryGrantModel $record): Action|false => self::expenses($record)->isEmpty() ? false : $action)
            ->action(static function (Action $action, TreasuryGrantModel $record, array $data): void {
                $read = json_decode(is_string($data['read'] ?? null) ? $data['read'] : '', true);
                $amounts = [];
                foreach (is_array($data['entries'] ?? null) ? $data['entries'] : [] as $id) {
                    $cents = is_string($id) && is_array($read) ? $read[$id] ?? null : null;
                    $amounts[(string) $id] = Money::fromCents(is_int($cents) ? $cents : 0);
                }

                if ($amounts === []) {
                    // The list is not even there once the last one of it is gone
                    if (is_array($read) && $read !== []) {
                        EntryActions::tell(self::text('spend.changed_meanwhile'));
                    }
                    $action->halt();
                }

                try {
                    app(EntryServiceInterface::class)->spendOnGrant($record->id, $amounts, EntryActions::actor());
                } catch (EntryRefusedException $refused) {
                    EntryActions::tell($refused->reason === EntryRefusal::ChangedMeanwhile ? self::text('spend.changed_meanwhile') : EntryActions::refusal($refused->reason));
                    $action->halt();
                } catch (EntryNotFoundException) {
                    EntryActions::tell(self::text('spend.changed_meanwhile'));
                    $action->halt();
                }

                Notification::make()->success()->title(trans_choice('treasury::messages.grants.spend.done', count($amounts), ['count' => count($amounts)]))->send();
                $record->refresh();
                GrantNotices::forget($record);
            });
    }

    /**
     * Hidden once money of the ledger is shared to it; the service checks again
     */
    public static function delete(): DeleteAction
    {
        return ConfirmedDeletion::configure(DeleteAction::make(), static function (string $id): ?string {
            try {
                app(GrantServiceInterface::class)->delete($id, EntryActions::actor());
            } catch (GrantRefusedException $refused) {
                return self::refusal($refused->reason);
            } catch (GrantNotFoundException) {
                // Deleted meanwhile: what was asked is done
            }

            return null;
        })
            ->hidden(static fn (TreasuryGrantModel $record, object $livewire): bool => ! $record->mayBeDeleted() && ! OpenDialog::isOf($livewire, 'delete', $record))
            ->modalDescription(self::text('delete_description'));
    }

    public static function refusal(GrantRefusal $refusal): string
    {
        // What to do about it depends on whether the opening can still be corrected
        return self::text('refusals.'.$refusal->value.($refusal === GrantRefusal::PendingOverLeft ? match (app(FiscalYearRepositoryInterface::class)->first()?->status) {
            FiscalYearStatus::Closed => '_closed',
            FiscalYearStatus::Approved => '_approved',
            default => '',
        } : ''));
    }

    public static function statusColour(string $status): string
    {
        return match (GrantStatus::from($status)) {
            GrantStatus::Requested => 'warning',
            GrantStatus::Granted => 'info',
            GrantStatus::Justified => 'success',
            GrantStatus::Closed, GrantStatus::Rejected => 'gray',
        };
    }

    /**
     * Those offered at once, the oldest first
     *
     * @return Collection<int, TreasuryEntryModel>
     */
    private static function expenses(TreasuryGrantModel $grant): Collection
    {
        return self::offered($grant)->with('grantShares')->orderBy('occurred_on')->orderBy('id')->limit(self::OFFERED)->get();
    }

    /**
     * The expenses of its activity, of years still open, with something of no grant. What gives
     * another grant back is not spent on this one.
     *
     * @return Builder<TreasuryEntryModel>
     */
    private static function offered(TreasuryGrantModel $grant): Builder
    {
        return TreasuryEntryModel::query()
            ->where('activity_id', $grant->activity_id)
            ->takingShares(GrantShareKind::Spent)
            ->whereNull('reverses_entry_id')
            ->whereHas('fiscalYear', static fn (Builder $years): Builder => $years->where('status', FiscalYearStatus::Open->value))
            ->whereHas('category', static fn (Builder $categories): Builder => $categories->where('model_line', '!=', ModelLine::RepaidGrants->value))
            ->whereDoesntHave('grantShares', static fn (Builder $shares): Builder => $shares->where('kind', GrantShareKind::Repaid->value))
            ->tap(self::notWhollyShared(...));
    }

    /**
     * Those with some part of no grant
     *
     * @param  Builder<TreasuryEntryModel>  $query
     * @return Builder<TreasuryEntryModel>
     */
    public static function notWhollyShared(Builder $query): Builder
    {
        return $query->whereRaw('amount_cents > (select coalesce(sum(shares.amount_cents), 0) from treasury_grant_shares shares where shares.entry_id = treasury_entries.id)');
    }

    private static function left(TreasuryEntryModel $entry): Money
    {
        return Money::fromCents($entry->amount_cents - (int) $entry->grantShares->sum('amount_cents'));
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('grants.'.$key, $replace);
    }
}
