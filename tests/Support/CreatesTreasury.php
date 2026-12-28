<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Application\DTOs\BalanceCheckDataDTO;
use Modules\Treasury\Application\DTOs\CategoryDataDTO;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\DTOs\PendingDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\DTOs\WriteOffDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Application\Services\CategoryServiceInterface;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Entities\WriteOff;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\BudgetSource;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\GrantLeavesMoneyException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\EquityPosition;
use Modules\Treasury\Domain\ValueObjects\GrantShare;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\OpeningBalance;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * Accounts and fiscal years for the tests, through the module's own services
 */
trait CreatesTreasury
{
    protected function anAccount(string $name = 'Banco', AccountType $type = AccountType::Bank, bool $isActive = true, ?string $iban = null): Account
    {
        return app(AccountServiceInterface::class)->create(new AccountDataDTO($name, $type, $iban, $isActive));
    }

    /**
     * Edits an account having read it as it is now
     */
    protected function editAccount(string $id, AccountDataDTO $data): Account
    {
        return app(AccountServiceInterface::class)->update($id, $data, app(AccountRepositoryInterface::class)->find($id)?->fingerprint() ?? '');
    }

    protected function aCategory(string $name = 'Alquiler', ModelLine $line = ModelLine::OtherCosts, bool $isPrize = false, bool $isActive = true): Category
    {
        $type = $line->takes(CategoryType::Income) ? CategoryType::Income : CategoryType::Expense;

        return app(CategoryServiceInterface::class)->create(new CategoryDataDTO($name, $type, $line, isPrize: $isPrize, isActive: $isActive));
    }

    protected function anEquityCategory(string $name = 'Préstamo', EquityKind $kind = EquityKind::Loan): Category
    {
        return app(CategoryServiceInterface::class)->create(new CategoryDataDTO($name, CategoryType::Equity, equityKind: $kind));
    }

    /**
     * Edits a category having read it as it is now
     */
    protected function editCategory(string $id, CategoryDataDTO $data, ?string $actorId = null): Category
    {
        return app(CategoryServiceInterface::class)->update($id, $data, app(CategoryRepositoryInterface::class)->find($id)?->fingerprint() ?? '', $actorId);
    }

    /**
     * An expense of 10 € on 1 March 2026 unless told otherwise, with the first active account and a
     * category made up when none is given
     *
     * @param  list<Voucher>  $vouchers
     * @param  list<GrantShare>  $grants
     */
    protected function anEntry(
        EntryKind $kind = EntryKind::Expense,
        int $cents = 1_000,
        string $on = '2026-03-01',
        ?string $accountId = null,
        ?string $toAccountId = null,
        ?string $categoryId = null,
        ?EquityMovement $movement = null,
        string $concept = 'Un apunte',
        array $vouchers = [],
        ?string $actorId = null,
        ?string $activityId = null,
        array $grants = [],
        ?string $settles = null,
        bool $whole = false,
    ): Entry {
        return app(EntryServiceInterface::class)->create(
            $this->entryData($kind, $cents, $on, $accountId, $toAccountId, $categoryId, $movement, $concept, activityId: $activityId, grants: $grants, settles: $settles, whole: $whole),
            new VoucherList($vouchers),
            $actorId,
        );
    }

    /**
     * @param  list<GrantShare>  $grants
     */
    protected function entryData(
        EntryKind $kind = EntryKind::Expense,
        int $cents = 1_000,
        string $on = '2026-03-01',
        ?string $accountId = null,
        ?string $toAccountId = null,
        ?string $categoryId = null,
        ?EquityMovement $movement = null,
        string $concept = 'Un apunte',
        ?string $counterparty = null,
        ?string $notes = null,
        ?string $activityId = null,
        array $grants = [],
        ?string $settles = null,
        bool $whole = false,
    ): EntryDataDTO {
        return new EntryDataDTO(
            kind: $kind,
            occurredOn: new DateTimeImmutable($on),
            accountId: $accountId ?? app(AccountRepositoryInterface::class)->all()[0]->id,
            amount: Money::fromCents($cents),
            concept: $concept,
            toAccountId: $toAccountId,
            categoryId: $categoryId ?? match ($kind) {
                EntryKind::Income => $this->usual('Donaciones'),
                EntryKind::Expense => $this->usual('Alquiler del local'),
                default => null,
            },
            movement: $movement,
            counterparty: $counterparty,
            notes: $notes,
            activityId: $activityId,
            grants: new GrantShareList($grants),
            settlesPendingId: $settles,
            settlesWhole: $whole,
        );
    }

    /**
     * Something a year leaves to be paid, 90 € of «Suministros», unless told otherwise
     */
    protected function aPending(
        FiscalYear $year,
        PendingDirection $direction = PendingDirection::Payable,
        int $cents = 9_000,
        string $concept = 'Luz de diciembre',
        ?string $categoryId = null,
        ?string $activityId = null,
        ?string $grantId = null,
    ): PendingItem {
        return app(PendingServiceInterface::class)->create($year->id, $this->pendingData($direction, $cents, $concept, $categoryId, $activityId, $grantId), null);
    }

    protected function pendingData(
        PendingDirection $direction = PendingDirection::Payable,
        int $cents = 9_000,
        string $concept = 'Luz de diciembre',
        ?string $categoryId = null,
        ?string $activityId = null,
        ?string $grantId = null,
    ): PendingDataDTO {
        return new PendingDataDTO($direction, $concept, Money::fromCents($cents), $categoryId ?? $this->usual($direction === PendingDirection::Payable ? 'Suministros' : 'Donaciones'), $activityId, $grantId);
    }

    /**
     * What is left of something pending
     *
     * @phpstan-impure
     */
    protected function leftOf(string $pendingId): int
    {
        return TreasuryPendingModel::query()->findOrFail($pendingId)->left()->cents;
    }

    /**
     * What is pending and is called so
     */
    protected function pendingCalled(string $concept): string
    {
        return TreasuryPendingModel::query()->where('concept', $concept)->sole()->id;
    }

    /**
     * Gives up all that is left having read it as it is now
     */
    protected function writeOff(string $pendingId, FiscalYear $year, string $category = 'Otros gastos', string $reason = 'No contestan', ?string $actorId = null): WriteOff
    {
        return app(PendingServiceInterface::class)->writeOff($pendingId, new WriteOffDataDTO($year->id, $this->usual($category), $reason), Money::fromCents($this->leftOf($pendingId)), $actorId);
    }

    protected function anActivity(string $name = 'Jornadas 2026'): Activity
    {
        return app(ActivityServiceInterface::class)->create(new ActivityDataDTO($name), null);
    }

    /**
     * One of 1.000 €, granted on 1 February 2026 for an activity made up when none is given
     */
    protected function aGrant(?string $activityId = null, GrantStatus $status = GrantStatus::Granted, string $reference = '2026/14'): Grant
    {
        return app(GrantServiceInterface::class)->create(
            $this->grantData($activityId ?? $this->anActivity('Jornadas '.Str::random(8))->id, $status, ['reference' => $reference]),
            null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function grantData(string $activityId, GrantStatus $status = GrantStatus::Granted, array $data = []): GrantDataDTO
    {
        return new GrantDataDTO(...[...[
            'granter' => 'Ayuntamiento', 'reference' => '2026/14', 'activityId' => $activityId, 'status' => $status,
            'granted' => Money::fromCents(100_000), 'grantedOn' => new DateTimeImmutable('2026-02-01'),
        ], ...$data]);
    }

    /**
     * Edits a grant having read it as it is now
     */
    protected function editGrant(string $id, GrantDataDTO $data, ?string $actorId = null): Grant
    {
        return app(GrantServiceInterface::class)->update($id, $data, app(GrantRepositoryInterface::class)->find($id)?->fingerprint() ?? '', $actorId);
    }

    /**
     * Edits a grant as editGrant(), and when it is closed with money left over, takes it
     */
    protected function closeGrant(string $id, GrantDataDTO $data, ?string $actorId = null): Grant
    {
        try {
            return $this->editGrant($id, $data, $actorId);
        } catch (GrantLeavesMoneyException $asked) {
            return $this->editGrant($id, $data->accepting($asked->left), $actorId);
        }
    }

    protected function share(Grant $grant, GrantShareKind $kind, int $cents): GrantShare
    {
        return new GrantShare($grant->id, $kind, Money::fromCents($cents));
    }

    /**
     * A draft with what is expected of each of the usual categories, by name, in cents
     *
     * @param  array<string, int>  $cents
     */
    protected function aDraft(BudgetOwner $owner, array $cents = ['Donaciones' => 50_000, 'Alquiler del local' => 30_000], BudgetSource $source = BudgetSource::Blank): Budget
    {
        app(BudgetServiceInterface::class)->startDraft($owner, $source, null);

        return $this->saveDraft($owner, $cents);
    }

    /**
     * Writes a draft having read it as it is now
     *
     * @param  array<string, int>  $cents  by the name of a category
     */
    protected function saveDraft(BudgetOwner $owner, array $cents, ?string $actorId = null): Budget
    {
        $amounts = [];

        foreach ($cents as $name => $amount) {
            $amounts[$this->usual($name)] = Money::fromCents($amount);
        }

        return app(BudgetServiceInterface::class)->saveDraft($owner, $amounts, $this->readDraft($owner), $actorId);
    }

    /**
     * Deletes a draft having read it as it is now
     */
    protected function deleteDraft(BudgetOwner $owner, ?string $actorId = null): void
    {
        app(BudgetServiceInterface::class)->deleteDraft($owner, $this->readDraft($owner), $actorId);
    }

    protected function readDraft(BudgetOwner $owner): string
    {
        $draft = app(BudgetRepositoryInterface::class)->draftOf($owner);

        return $draft instanceof Budget ? app(BudgetServiceInterface::class)->fingerprint($draft) : '';
    }

    /**
     * Approves the draft of a fiscal year having read it as it is now
     */
    protected function approveBudget(FiscalYear $year, string $on = '2026-03-14', string $minutes = 'Acta 1/2026', ?string $actorId = null): Budget
    {
        return app(BudgetServiceInterface::class)->approve($year->id, new DateTimeImmutable($on), $minutes, $this->readDraft(BudgetOwner::fiscalYear($year->id)), $actorId);
    }

    protected function fixBudget(Activity $activity, ?string $actorId = null): Budget
    {
        return app(BudgetServiceInterface::class)->fix($activity->id, $this->readDraft(BudgetOwner::activity($activity->id)), $actorId);
    }

    /**
     * Edits an activity having read it as it is now
     */
    protected function editActivity(string $id, ActivityDataDTO $data, ?string $actorId = null): Activity
    {
        return app(ActivityServiceInterface::class)->update($id, $data, app(ActivityRepositoryInterface::class)->find($id)?->fingerprint() ?? '', $actorId);
    }

    /**
     * The id of one of the usual categories, which every site starts with
     */
    protected function usual(string $name): string
    {
        return TreasuryCategoryModel::query()->where('name', $name)->sole()->id;
    }

    /**
     * Edits an entry having read it as it is now
     */
    protected function editEntry(string $id, EntryDataDTO $data, ?string $actorId = null): Entry
    {
        return app(EntryServiceInterface::class)->update($id, $data, app(EntryRepositoryInterface::class)->find($id)?->fingerprint() ?? '', $actorId);
    }

    /**
     * Deletes an entry having read it as it is now
     */
    protected function deleteEntry(string $id, ?string $actorId = null): void
    {
        app(EntryServiceInterface::class)->delete($id, app(EntryRepositoryInterface::class)->find($id)?->fingerprint() ?? '', $actorId);
    }

    /**
     * Checks an account having seen what the ledger says now, on 1 March 2026 unless told otherwise
     */
    protected function aCheck(Account $account, int $cents, string $on = '2026-03-01', ?string $note = null, ?string $actorId = null): BalanceCheck
    {
        $checks = app(BalanceCheckServiceInterface::class);
        $day = new DateTimeImmutable($on);

        return $checks->check(new BalanceCheckDataDTO($account->id, $day, Money::fromCents($cents), $note), $checks->book($account->id, $day), $actorId);
    }

    /**
     * Undoes an entry having read what is left of it now
     */
    protected function reverse(string $id, ReversalDataDTO $data, ?string $actorId = null): Entry
    {
        $entries = app(EntryRepositoryInterface::class);
        $left = $entries->find($id)?->amount->minus($entries->reversedOf($id)) ?? Money::zero();

        return app(EntryServiceInterface::class)->reverse($id, $data, $left, $actorId);
    }

    /**
     * What the history of something says, oldest first: action, who, and «field name: from → to»
     *
     * @return list<array{string, string|null, list<string>}>
     */
    protected function history(ChangeSubject $subject, string $id): array
    {
        return array_values(TreasuryChangeModel::query()
            ->where('subject_type', $subject->value)
            ->where('subject_id', $id)
            ->orderBy('id')
            ->get()
            ->map(static fn (TreasuryChangeModel $change): array => [$change->action, $change->actor_id, array_map(
                static fn (array $field): string => trim($field['field'].' '.$field['name']).': '.($field['from'] ?? '-').' → '.($field['to'] ?? '-'),
                $change->changes,
            )])
            ->all());
    }

    /**
     * @param  array<string, int>  $balances  account id => cents
     * @param  list<EquityPosition>  $equity
     * @param  list<Pending>  $pendings
     */
    protected function opening(array $balances, array $equity = [], array $pendings = []): Opening
    {
        $of = [];

        foreach ($balances as $accountId => $cents) {
            $of[] = new OpeningBalance($accountId, Money::fromCents($cents));
        }

        return new Opening($of, $equity, $pendings);
    }

    protected function equity(EquityKind $kind, string $name, int $cents, ?string $categoryId = null): EquityPosition
    {
        return new EquityPosition($categoryId, $kind, CatalogueName::fromString($name), Money::fromCents($cents));
    }

    protected function pending(PendingDirection $direction, string $concept, int $cents, ?string $id = null): Pending
    {
        return new Pending($id, $direction, $concept, Money::fromCents($cents));
    }

    /**
     * The first fiscal year, with one account holding 100 € unless told otherwise
     */
    protected function firstYear(string $startsOn = '2026-01-01', ?Opening $opening = null): FiscalYear
    {
        return app(OpeningServiceInterface::class)->openFirstYear(
            $startsOn,
            $opening ?? $this->opening([$this->anAccount()->id => 10_000]),
            null,
        );
    }

    /**
     * Corrects the opening having read the one there is now
     */
    protected function correct(Opening $opening): void
    {
        $service = app(OpeningServiceInterface::class);
        $service->change($opening, $service->current()?->fingerprint() ?? '', null);
    }

    /**
     * Saves the settings having read those there are now
     */
    protected function saveSettings(TreasurySettings $settings): void
    {
        $service = app(TreasurySettingsInterface::class);
        $service->save($settings, $service->current());
    }

    /**
     * Closes a year on the day after it ends, having read its accounts as they are then
     */
    protected function closeYear(string $id, ?string $actorId = null): FiscalYear
    {
        $closings = app(ClosingServiceInterface::class);

        return $this->afterTheEndOf($id, static fn (): FiscalYear => $closings->close($id, $closings->show($id)->fingerprint(), $actorId));
    }

    protected function reopenYear(string $id, ?string $actorId = null): FiscalYear
    {
        return app(ClosingServiceInterface::class)->reopen($id, $actorId);
    }

    /**
     * Approves a closed year on the day after it ends, having read the accounts it was closed with
     */
    protected function approveYear(string $id, string $minutes = 'Acta 2/2027', ?string $actorId = null): FiscalYear
    {
        $closings = app(ClosingServiceInterface::class);

        return $this->afterTheEndOf($id, static fn (): FiscalYear => $closings->approve($id, app(TimezoneServiceInterface::class)->today(), $minutes, $closings->show($id)->fingerprint(), $actorId));
    }

    protected function closed(FiscalYear $year): FiscalYear
    {
        return $this->closeYear($year->id);
    }

    protected function approved(FiscalYear $year): FiscalYear
    {
        $this->closed($year);

        return $this->approveYear($year->id);
    }

    /**
     * Whatever the day of the test is, which stays as it was: most of them happen in the middle of a year
     *
     * @param  Closure(): FiscalYear  $do
     */
    private function afterTheEndOf(string $yearId, Closure $do): FiscalYear
    {
        $ends = app(FiscalYearRepositoryInterface::class)->find($yearId)?->endsOn;
        $now = Carbon::now();

        if (! $ends instanceof DateTimeImmutable || $ends->format('Y-m-d') < $now->format('Y-m-d')) {
            return $do();
        }

        $this->travelTo($ends->modify('+1 day')->setTime(12, 0));

        try {
            return $do();
        } finally {
            $this->travelTo($now);
        }
    }
}
