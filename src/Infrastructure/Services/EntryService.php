<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\DTOs\ReversalOptionsDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class EntryService implements EntryServiceInterface
{
    public function __construct(
        private EntryRepositoryInterface $entries,
        private VoucherRepositoryInterface $vouchers,
        private FiscalYearRepositoryInterface $years,
        private AccountRepositoryInterface $accounts,
        private CategoryRepositoryInterface $categories,
        private ActivityRepositoryInterface $activities,
        private ChangeLogInterface $changes,
        private TimezoneServiceInterface $timezones,
        private TreasuryWriteLock $lock,
    ) {}

    public function create(EntryDataDTO $data, VoucherList $vouchers, ?string $actorId): Entry
    {
        return DB::transaction(function () use ($data, $vouchers, $actorId): Entry {
            $this->lock->share();
            $entry = $this->entry(Str::uuid7()->toString(), $data, $this->openYearOf($data->occurredOn), null, $actorId);
            $this->refuse($this->placesRefusal($entry, null));
            $this->entries->save($entry);
            $this->vouchers->replace($entry->id, $vouchers);
            $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::Created, [], $actorId);

            return $entry;
        });
    }

    public function update(string $id, EntryDataDTO $data, string $read, ?string $actorId): Entry
    {
        return DB::transaction(function () use ($id, $data, $read, $actorId): Entry {
            $this->lock->share();
            $before = $this->entries->lock($id) ?? throw EntryNotFoundException::withId($id);
            $this->refuse($this->stateRefusal($this->yearOf($before)));
            $this->refuse($before->isAutomatic() && $before->isReversal() ? EntryRefusal::FollowsItsSource : null);
            $this->refuse(hash_equals($before->fingerprint(), $read) ? null : EntryRefusal::ChangedMeanwhile);
            $data = match (true) {
                $before->isReversal() => $this->keepingWhatItUndoes($before, $data),
                $before->isAutomatic() => $this->keepingWhatItsSourceSays($before, $data),
                default => $data,
            };
            $after = $this->entry($id, $data, $this->openYearOf($data->occurredOn), $before->reversesEntryId, $before->createdBy, $before->paymentId);
            $this->refuse($before->reversesEntryId === null ? $this->placesRefusal($after, $before) : $this->reversalFits($after, $before->reversesEntryId, $before->fiscalYearId));
            $changes = $before->changesTo($after, $this->names());

            // Saved as it was: nothing to tell
            if ($changes !== []) {
                $this->entries->save($after);
                $this->changes->add(ChangeSubject::Entry, $id, ChangeAction::Updated, $changes, $actorId);
            }

            return $after;
        });
    }

    public function delete(string $id, ?string $actorId): void
    {
        DB::transaction(function () use ($id, $actorId): void {
            $this->lock->share();
            $entry = $this->entries->lock($id) ?? throw EntryNotFoundException::withId($id);
            $this->refuse($entry->isAutomatic() ? EntryRefusal::FollowsItsSource : null);
            $this->refuse($this->stateRefusal($this->yearOf($entry)));
            $changes = [...$this->undoneBy($entry), ...$entry->changesTo(null, $this->names()), ...$this->vouchers->of($id)->changesTo(new VoucherList)];
            $this->vouchers->replace($id, new VoucherList);
            $this->entries->delete($id);
            $this->changes->add(ChangeSubject::Entry, $id, ChangeAction::Deleted, $changes, $actorId);
        });
    }

    public function reverse(string $id, ReversalDataDTO $data, Money $left, ?string $actorId): Entry
    {
        return DB::transaction(function () use ($id, $data, $left, $actorId): Entry {
            $this->lock->share();
            // Two reversals of the same entry wait for each other, so they never add up to too much
            $original = $this->entries->lock($id) ?? throw EntryNotFoundException::withId($id);
            $this->refuse($this->leftOf($original)->cents === $left->cents ? null : EntryRefusal::ChangedMeanwhile);
            $this->refuse($this->reversalRefusalOf($original));
            $reversal = $this->entry(Str::uuid7()->toString(), $this->keepingWhatItUndoes($original, new EntryDataDTO(
                kind: $original->kind,
                occurredOn: $data->occurredOn,
                accountId: $original->accountId,
                amount: $data->amount,
                concept: $data->concept,
                counterparty: $original->counterparty,
                notes: $data->notes,
            )), $this->openYearOf($data->occurredOn), $id, $actorId);
            $this->refuse($this->reversalFits($reversal, $id));
            $this->entries->save($reversal);
            $this->changes->add(ChangeSubject::Entry, $reversal->id, ChangeAction::Created, [], $actorId);

            return $reversal;
        });
    }

    public function reversalRefusal(string $id): ?EntryRefusal
    {
        return $this->reversalRefusalOf($this->entries->find($id) ?? throw EntryNotFoundException::withId($id));
    }

    public function reversalOptions(string $id): ?ReversalOptionsDTO
    {
        $entry = $this->entries->find($id) ?? throw EntryNotFoundException::withId($id);
        $year = $this->years->oldestOpen();

        if ($this->reversalRefusalOf($entry) instanceof EntryRefusal || ! $year instanceof FiscalYear) {
            return null;
        }

        return new ReversalOptionsDTO($this->leftOf($entry), $year->startsOn, min($year->endsOn, $this->today()));
    }

    private function reversalRefusalOf(Entry $entry): ?EntryRefusal
    {
        $year = $this->years->oldestOpen();

        return match (true) {
            $entry->isReversal() => EntryRefusal::IsReversal,
            $entry->isAutomatic() => EntryRefusal::FollowsItsSource,
            $this->yearOf($entry)->status !== FiscalYearStatus::Approved => EntryRefusal::NotApproved,
            ! $this->leftOf($entry)->isPositive() => EntryRefusal::NothingLeft,
            ! $year instanceof FiscalYear || $year->startsOn > $this->today() => EntryRefusal::NoFiscalYear,
            default => null,
        };
    }

    /**
     * What is still to be undone of it
     */
    private function leftOf(Entry $entry): Money
    {
        return $entry->amount->minus($this->entries->reversedOf($entry->id));
    }

    /**
     * What a deleted reversal undid, for the history: without it, one of an expense reads as an
     * expense
     *
     * @return list<FieldChange>
     */
    private function undoneBy(Entry $entry): array
    {
        $undone = $entry->reversesEntryId === null ? null : $this->entries->find($entry->reversesEntryId);

        return $undone instanceof Entry
            ? [new FieldChange('reverses_occurred_on', $undone->occurredOn->format('Y-m-d'), null), new FieldChange('reverses_concept', $undone->concept, null)]
            : [];
    }

    /**
     * What only a reversal has to hold, once its day is in an open year
     *
     * @param  string|null  $yearId  the one it is in already: it may stay there though an earlier
     *                               one has been reopened since
     */
    private function reversalFits(Entry $reversal, string $originalId, ?string $yearId = null): ?EntryRefusal
    {
        $original = $this->entries->lock($originalId) ?? throw EntryNotFoundException::withId($originalId);

        return match (true) {
            $reversal->fiscalYearId !== $yearId && $this->years->oldestOpen()?->id !== $reversal->fiscalYearId => EntryRefusal::NotInOldestOpenYear,
            $this->entries->reversedOf($originalId, $reversal->id)->plus($reversal->amount)->cents > $original->amount->cents => EntryRefusal::ReversedTooMuch,
            default => null,
        };
    }

    /**
     * A reversal undoes what was entered where it was entered: its kind, accounts, category and
     * activity are those of the other, switched off or archived or not
     */
    private function keepingWhatItUndoes(Entry $original, EntryDataDTO $data): EntryDataDTO
    {
        return new EntryDataDTO(
            kind: $original->kind,
            occurredOn: $data->occurredOn,
            accountId: $original->accountId,
            amount: $data->amount,
            concept: $data->concept,
            toAccountId: $original->toAccountId,
            categoryId: $original->categoryId,
            movement: $original->movement,
            counterparty: $data->counterparty,
            notes: $data->notes,
            activityId: $original->activityId,
        );
    }

    /**
     * How much, when and what for are its source's; where it is filed and its notes, of whoever
     * looks after the ledger. Nobody says who paid here: its source does, to who may see it.
     */
    private function keepingWhatItsSourceSays(Entry $entry, EntryDataDTO $data): EntryDataDTO
    {
        return new EntryDataDTO(
            kind: $entry->kind,
            occurredOn: $entry->occurredOn,
            accountId: $data->accountId,
            amount: $entry->amount,
            concept: $entry->concept,
            categoryId: $data->categoryId,
            notes: $data->notes,
            activityId: $data->activityId,
        );
    }

    private function entry(string $id, EntryDataDTO $data, FiscalYear $year, ?string $reversesEntryId, ?string $createdBy, ?string $paymentId = null): Entry
    {
        return new Entry(
            id: $id,
            fiscalYearId: $year->id,
            kind: $data->kind,
            occurredOn: $data->occurredOn,
            accountId: $data->accountId,
            amount: $data->amount,
            concept: $data->concept,
            toAccountId: $data->kind === EntryKind::Transfer ? $data->toAccountId : null,
            categoryId: $data->kind === EntryKind::Transfer ? null : $data->categoryId,
            movement: $data->kind === EntryKind::Equity ? $data->movement : null,
            counterparty: $data->counterparty,
            notes: $data->notes,
            reversesEntryId: $reversesEntryId,
            createdBy: $createdBy,
            activityId: $data->kind->takesActivity() ? $data->activityId : null,
            paymentId: $paymentId,
        );
    }

    /**
     * Whether its accounts, its category and its activity can be used; those it already had, switched
     * off or archived or not
     */
    private function placesRefusal(Entry $entry, ?Entry $before): ?EntryRefusal
    {
        $had = [$before?->accountId, $before?->toAccountId];

        foreach (array_filter([$entry->accountId, $entry->toAccountId]) as $accountId) {
            $account = $this->accounts->find($accountId);

            if (! $account instanceof Account || (! $account->isActive && ! in_array($accountId, $had, true))) {
                return EntryRefusal::AccountUnavailable;
            }
        }

        if ($entry->activityId !== null && $entry->activityId !== $before?->activityId) {
            $activity = $this->activities->find($entry->activityId);

            if (! $activity instanceof Activity || $activity->isArchived) {
                return EntryRefusal::ActivityUnavailable;
            }
        }

        if ($entry->categoryId === null) {
            return null;
        }

        $category = $this->categories->find($entry->categoryId);

        if ($entry->isAutomatic() && $category?->reserved === ReservedCategory::Grants) {
            return EntryRefusal::AutomaticInGrants;
        }

        return $category instanceof Category
            && ($category->isActive || $category->id === $before?->categoryId)
            && $category->type === $entry->kind->categoryType()
            && $category->equityKind === $entry->movement?->kind()
                ? null
                : EntryRefusal::CategoryUnavailable;
    }

    /**
     * @throws EntryRefusedException unless the day has come and its year takes entries
     */
    private function openYearOf(DateTimeImmutable $day): FiscalYear
    {
        // Calendar days compared as written: today is the display zone's
        $this->refuse($day->format('Y-m-d') > $this->today()->format('Y-m-d') ? EntryRefusal::FutureDate : null);
        $year = $this->years->containing($day) ?? throw EntryRefusedException::because(EntryRefusal::NoFiscalYear);
        $this->refuse($this->stateRefusal($year));

        return $year;
    }

    private function yearOf(Entry $entry): FiscalYear
    {
        return $this->years->find($entry->fiscalYearId) ?? throw EntryRefusedException::because(EntryRefusal::NoFiscalYear);
    }

    private function stateRefusal(FiscalYear $year): ?EntryRefusal
    {
        return match ($year->status) {
            FiscalYearStatus::Open => null,
            FiscalYearStatus::Closed => EntryRefusal::YearClosed,
            FiscalYearStatus::Approved => EntryRefusal::YearApproved,
        };
    }

    /**
     * Today where people are, as the day it is written
     */
    private function today(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->timezones->today()->format('Y-m-d'));
    }

    /**
     * @return array<string, string>
     */
    private function names(): array
    {
        return [...$this->accounts->names(), ...$this->categories->names(), ...$this->activities->names()];
    }

    private function refuse(?EntryRefusal $refusal): void
    {
        if ($refusal instanceof EntryRefusal) {
            throw EntryRefusedException::because($refusal);
        }
    }
}
