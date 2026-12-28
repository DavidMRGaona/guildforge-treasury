<?php

declare(strict_types=1);

namespace Modules\Treasury\Filament\Support;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Treasury\Application\DTOs\YearAccountsDTO;
use Modules\Treasury\Application\Services\StatementStandingsInterface;
use Modules\Treasury\Domain\Enums\BalanceSection;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PaymentState;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\ValueObjects\Accounts\BalanceItem;
use Modules\Treasury\Domain\ValueObjects\Accounts\CheckedBalance;
use Modules\Treasury\Domain\ValueObjects\Accounts\GrantOutcome;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBudgetModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * What to look at before a year is closed, each with where to put it right. None of them stops it:
 * what does is a refusal of the service.
 *
 * @phpstan-type Told array{title: string, text: string, entries: list<array{url: string, text: string}>, more: string|null}
 */
final class ClosingNotices
{
    /** Names told with a notice; how many more there are is said */
    private const int SHOWN = 5;

    /**
     * @return list<Told>
     */
    public static function of(TreasuryFiscalYearModel $year, YearAccountsDTO $closing): array
    {
        $accounts = $closing->accounts;
        $ledger = static fn (string $notice): string => TreasuryEntryResource::getUrl('index', ['filters' => ['fiscal_year_id' => ['value' => $year->id], 'notice' => ['value' => $notice]]]);
        $entries = static fn (): Builder => TreasuryEntryModel::query()->where('fiscal_year_id', $year->id);
        $items = static fn (BalanceSection $section): array => array_map(self::item(...), $accounts->balance->of($section));
        $accountsPage = TreasuryAccountResource::getUrl();
        $grantsPage = TreasuryGrantResource::getUrl();
        // What comes after the year is of the next one
        $shortfalls = Shortfalls::all($accounts->endsOn);

        return array_values(array_filter([
            self::counted('unclassified', TreasuryEntryResource::unclassified($entries())->count(), $ledger('unclassified')),
            self::counted('source_unavailable', TreasuryEntryResource::sourceUnavailable($entries())->count(), $ledger('source_unavailable')),
            self::counted('payments_waiting', self::waitingIn($year), TreasuryEntryResource::getUrl('payments')),
            self::named('unchecked', array_values(array_map(
                static fn (CheckedBalance $check): string => $check->name,
                array_filter($accounts->checks, static fn (CheckedBalance $check): bool => ! $check->isSquared()),
            )), $accountsPage, ['day' => $year->ends_on->format('d/m/Y')]),
            self::bankLines($accounts->endsOn),
            $shortfalls === [] ? null : self::told('shortfalls', ['shortfalls' => implode(' ', $shortfalls)], $accountsPage),
            self::counted('grant_unshared', TreasuryEntryResource::grantUnshared($entries())->count(), $ledger('grant_unshared')),
            self::counted('grant_expenses', self::expensesToShare($entries())->count(), $grantsPage),
            self::toCollectTwice($accounts->grants, $grantsPage),
            $year->isFirst() ? self::leftUnsaid($grantsPage) : null,
            self::leftUnsettled($entries()),
            self::named('grants_unspent', $items(BalanceSection::GrantsUnspent), $grantsPage),
            self::named('grants_closed', array_values(array_map(
                static fn (GrantOutcome $grant): string => $grant->label(),
                array_filter($accounts->grants, static fn (GrantOutcome $grant): bool => $grant->leavesMoneyInYear()),
            )), $grantsPage),
            self::named('third_parties', $items(BalanceSection::ThirdParties), TreasuryEntryResource::getUrl()),
            self::named('third_party_advances', $items(BalanceSection::ThirdPartyAdvances), TreasuryEntryResource::getUrl()),
            self::named('old_pendings', array_values(array_map(self::item(...), array_filter(
                [...$accounts->balance->of(BalanceSection::Receivables), ...$accounts->balance->of(BalanceSection::Payables)],
                static fn (BalanceItem $item): bool => $item->detail !== $accounts->year,
            ))), TreasuryPendingResource::getUrl()),
            self::budget($year),
            $closing->report->text === null ? self::told('no_report') : null,
            $accounts->publicFunding->mayApply() ? self::told('public_funding', [
                'received' => TreasuryTexts::money($accounts->publicFunding->received),
                'collected' => TreasuryTexts::money($accounts->publicFunding->collected),
                'imputed' => TreasuryTexts::money($accounts->publicFunding->imputed),
                'income' => TreasuryTexts::money($accounts->publicFunding->income),
            ]) : null,
        ]));
    }

    /**
     * While a closed year waits for the general assembly: the grants whose terms are others since. The
     * copy keeps what it said, and what changes counts in the next year.
     *
     * @return list<Told>
     */
    public static function whileItWaits(YearAccountsDTO $closing): array
    {
        $accounts = $closing->accounts;
        $now = TreasuryGrantModel::query()
            ->where(static fn (Builder $query): Builder => $query
                ->whereKey(array_map(static fn (GrantOutcome $grant): string => $grant->grantId, $accounts->grants))
                // What there was before the first year may have been said since of one the copy does not have
                ->orWhere(static fn (Builder $query): Builder => $query->withBefore())
                ->orWhereHas('openingPendings'))
            ->with('openingPendings')
            ->orderBy('granter')
            ->orderBy('reference')
            ->get();
        $changed = $now->filter(static function (TreasuryGrantModel $grant) use ($accounts): bool {
            $was = $accounts->grant($grant->id);

            return ! $was instanceof GrantOutcome
                || $grant->granted_cents !== $was->granted?->cents
                || $grant->granted_on?->format('Y-m-d') !== $was->grantedOn?->format('Y-m-d')
                || ($grant->status === GrantStatus::Closed->value) !== ($was->status === GrantStatus::Closed)
                || $grant->already()->cents !== $was->already->cents
                || ($grant->spent_before_cents ?? 0) !== $was->spentBefore->cents;
        });

        $told = self::named('grants_changed', array_values($changed->map(static fn (TreasuryGrantModel $grant): string => $grant->label())->all()), TreasuryGrantResource::getUrl());

        return $told === null ? [] : [$told];
    }

    /**
     * Grants with more spent before the first year than what came in, which their accounts say is to be
     * collected, while the opening has something to be collected that nobody says whose it is: it may be
     * the same money
     *
     * @param  list<GrantOutcome>  $grants
     * @return Told|null
     */
    private static function toCollectTwice(array $grants, string $link): ?array
    {
        $names = array_values(array_map(
            static fn (GrantOutcome $grant): string => $grant->label(),
            array_filter($grants, static fn (GrantOutcome $grant): bool => $grant->position->isPositive() && $grant->spentBefore->cents > $grant->already->cents),
        ));
        $pendings = $names === [] ? [] : array_values(TreasuryPendingModel::query()
            ->ofOpeningToCollect()
            ->whereNull('grant_id')
            ->withSum('writeOffs as given_up', 'amount_cents')
            ->orderBy('sort')
            ->get()
            ->filter(static fn (TreasuryPendingModel $pending): bool => $pending->amount_cents > (int) $pending->getAttribute('given_up'))
            ->map(static fn (TreasuryPendingModel $pending): string => $pending->concept)
            ->all());

        return $pendings === [] ? null : self::named('collected_twice', $names, $link, ['pendings' => self::listed($pendings)]);
    }

    /**
     * Grants that had money left when the first year opened, while the opening has something to be paid that
     * nobody says whose it is: it may be that money. Only in that year, since the opening cannot be corrected
     * once it is approved
     *
     * @return Told|null
     */
    private static function leftUnsaid(string $link): ?array
    {
        $pendings = TreasuryPendingModel::query()->ofOpeningToPay()->whereNull('grant_id')->orderBy('sort')->get()
            ->map(static fn (TreasuryPendingModel $pending): string => $pending->concept)
            ->all();
        $names = $pendings === [] ? [] : TreasuryGrantModel::query()->with('openingPendings')->where(static fn (Builder $query): Builder => $query->withBefore()->orWhereHas('openingPendings'))->orderBy('granter')->orderBy('reference')->get()
            ->filter(static fn (TreasuryGrantModel $grant): bool => $grant->leftUnsaid()->isPositive())
            ->map(static fn (TreasuryGrantModel $grant): string => $grant->label())
            ->all();

        return self::named('left_unsaid', array_values($names), $link, ['pendings' => self::listed(array_values($pendings))]);
    }

    /**
     * What was spent or given back of a grant while the opening still has money of it to be paid, when the
     * entry does not settle it or does with less than it could now: that money may have gone out already,
     * and be told as if it were owed
     *
     * @param  Builder<TreasuryEntryModel>  $entries
     * @return Told|null
     */
    private static function leftUnsettled(Builder $entries): ?array
    {
        /** @var array<string, string> $grants by what is pending of each */
        $grants = TreasuryPendingModel::query()->ofOpeningToPay()->whereNotNull('grant_id')->outstanding()->pluck('grant_id', 'id')->all();
        $told = $grants === [] ? [] : $entries
            ->where('kind', EntryKind::Expense->value)
            ->whereNull('reverses_entry_id')
            ->whereHas('grantShares', static fn (Builder $shares): Builder => $shares->whereIn('grant_id', $grants))
            ->with('grantShares')
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get()
            ->filter(static fn (TreasuryEntryModel $entry): bool => $entry->settles_pending_id === null
                || abs($entry->settled_cents) < $entry->grantShares->where('grant_id', $grants[$entry->settles_pending_id] ?? null)->sum('amount_cents'))
            ->values()
            ->all();
        $more = count($told) - self::SHOWN;

        return $told === [] ? null : [
            'title' => trans_choice('treasury::messages.closing.notices.left_unsettled.title', count($told), ['count' => count($told)]),
            'text' => self::text('left_unsettled.text'),
            'entries' => array_map(static fn (TreasuryEntryModel $entry): array => [
                'url' => TreasuryEntryResource::getUrl('edit', ['record' => $entry->id]),
                'text' => TreasuryTexts::text('grants.notices.entry', ['concept' => $entry->concept, 'day' => $entry->occurred_on->format('d/m/Y'), 'amount' => TreasuryTexts::money(Money::fromCents($entry->amount_cents))]),
            ], array_slice($told, 0, self::SHOWN)),
            'more' => $more > 0 ? trans_choice('treasury::messages.grants.notices.more', $more, ['count' => $more]) : null,
        ];
    }

    /**
     * What the bank says until its last day and nobody has dealt with: some of it may be missing in
     * the ledger
     *
     * @return Told|null
     */
    private static function bankLines(DateTimeImmutable $until): ?array
    {
        $pending = app(StatementStandingsInterface::class)->pendingUntil($until);
        $names = [];

        foreach (TreasuryAccountModel::query()->whereKey(array_keys($pending))->orderBy('sort')->orderBy('id')->pluck('name', 'id') as $id => $name) {
            $names[] = self::text('bank_lines.account', ['name' => $name, 'count' => (string) $pending[$id]]);
        }

        return self::counted('bank_lines', array_sum($pending), TreasuryStatementLineResource::getUrl(), ['day' => $until->format('d/m/Y'), 'names' => implode(', ', $names)]);
    }

    /**
     * Payments of its days the ledger does not say yet
     */
    private static function waitingIn(TreasuryFiscalYearModel $year): int
    {
        return TreasuryPaymentModel::query()
            ->where('state', PaymentState::Waiting->value)
            ->whereDate('paid_on', '>=', $year->starts_on->format('Y-m-d'))
            ->whereDate('paid_on', '<=', $year->ends_on->format('Y-m-d'))
            ->count();
    }

    /**
     * Expenses of the activity of a grant that still takes them, with some part of no grant. One that
     * settles what a closing left and a grant pays for is of that grant already.
     *
     * @param  Builder<TreasuryEntryModel>  $entries
     * @return Builder<TreasuryEntryModel>
     */
    private static function expensesToShare(Builder $entries): Builder
    {
        $taking = array_map(static fn (GrantStatus $status): string => $status->value, GrantStatus::taking(GrantShareKind::Spent));

        return GrantActions::notWhollyShared($entries
            ->where('kind', EntryKind::Expense->value)
            ->whereNull('payment_id')
            ->whereNull('reverses_entry_id')
            ->whereDoesntHave('reversals')
            ->whereNot(static fn (Builder $entries): Builder => $entries
                ->whereRaw('-settled_cents >= amount_cents')
                ->whereHas('pending', static fn (Builder $pendings): Builder => $pendings->where('origin', PendingOrigin::Closing->value)->whereNotNull('grant_id')))
            ->whereIn('activity_id', TreasuryGrantModel::query()->select('activity_id')->whereIn('status', $taking))
            ->whereNotIn('category_id', TreasuryCategoryModel::query()->select('id')->where('model_line', ModelLine::RepaidGrants->value)));
    }

    /**
     * @return Told|null
     */
    private static function budget(TreasuryFiscalYearModel $year): ?array
    {
        $kind = match (true) {
            BudgetActions::draftOf($year) instanceof TreasuryBudgetModel => 'budget_draft',
            ! BudgetActions::currentOf($year) instanceof TreasuryBudgetModel => 'no_budget',
            default => null,
        };

        return $kind === null ? null : self::told($kind, link: TreasuryBudgetResource::getUrl('view', ['record' => $year->id]));
    }

    private static function item(BalanceItem $item): string
    {
        return self::text('item', ['name' => $item->name, 'amount' => TreasuryTexts::money($item->amount)]);
    }

    /**
     * @param  array<string, string>  $replace
     * @return Told|null
     */
    private static function counted(string $kind, int $count, string $link, array $replace = []): ?array
    {
        return $count === 0 ? null : [...self::told($kind, $replace, $link), 'title' => trans_choice('treasury::messages.closing.notices.'.$kind.'.title', $count, ['count' => $count])];
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, string>  $replace
     * @return Told|null
     */
    private static function named(string $kind, array $names, string $link, array $replace = []): ?array
    {
        return $names === [] ? null : self::told($kind, [...$replace, 'names' => self::listed($names)], $link);
    }

    /**
     * @param  list<string>  $names
     */
    private static function listed(array $names): string
    {
        $more = count($names) - self::SHOWN;
        $told = implode(', ', array_slice($names, 0, self::SHOWN));

        return $more > 0 ? self::text('more', ['names' => $told, 'count' => (string) $more]) : $told;
    }

    /**
     * @param  array<string, string>  $replace
     * @return Told
     */
    private static function told(string $kind, array $replace = [], ?string $link = null): array
    {
        return [
            'title' => self::text($kind.'.title', $replace),
            'text' => self::text($kind.'.text', $replace),
            'entries' => $link === null ? [] : [['url' => $link, 'text' => self::text($kind.'.link')]],
            'more' => null,
        ];
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return TreasuryTexts::text('closing.notices.'.$key, $replace);
    }
}
