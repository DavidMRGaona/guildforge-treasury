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
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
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
            $this->refuse(hash_equals($before->fingerprint(), $read) ? null : EntryRefusal::ChangedMeanwhile);
            $after = $this->entry($id, $before->isReversal() ? $this->keepingWhatItUndoes($before, $data) : $data, $this->openYearOf($data->occurredOn), $before->reversesEntryId, $before->createdBy);
            $this->refuse($before->reversesEntryId === null ? $this->placesRefusal($after, $before) : $this->reversalFits($after, $before->reversesEntryId));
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
            $this->refuse($this->stateRefusal($this->yearOf($entry)));
            $changes = [...$entry->changesTo(null, $this->names()), ...$this->vouchers->of($id)->changesTo(new VoucherList)];
            $this->vouchers->replace($id, new VoucherList);
            $this->entries->delete($id);
            $this->changes->add(ChangeSubject::Entry, $id, ChangeAction::Deleted, $changes, $actorId);
        });
    }

    public function reverse(string $id, ReversalDataDTO $data, ?string $actorId): Entry
    {
        return DB::transaction(function () use ($id, $data, $actorId): Entry {
            $this->lock->share();
            // Two reversals of the same entry wait for each other, so they never add up to too much
            $original = $this->entries->lock($id) ?? throw EntryNotFoundException::withId($id);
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

        return new ReversalOptionsDTO($entry->amount->minus($this->entries->reversedOf($id)), $year->startsOn, min($year->endsOn, $this->today()));
    }

    private function reversalRefusalOf(Entry $entry): ?EntryRefusal
    {
        $year = $this->years->oldestOpen();

        return match (true) {
            $entry->isReversal() => EntryRefusal::IsReversal,
            $this->yearOf($entry)->status !== FiscalYearStatus::Approved => EntryRefusal::NotApproved,
            ! $entry->amount->minus($this->entries->reversedOf($entry->id))->isPositive() => EntryRefusal::ReversedTooMuch,
            ! $year instanceof FiscalYear || $year->startsOn > $this->today() => EntryRefusal::NoFiscalYear,
            default => null,
        };
    }

    /**
     * What only a reversal has to hold, once its day is in an open year
     */
    private function reversalFits(Entry $reversal, string $originalId): ?EntryRefusal
    {
        $original = $this->entries->lock($originalId) ?? throw EntryNotFoundException::withId($originalId);

        return match (true) {
            $this->years->oldestOpen()?->id !== $reversal->fiscalYearId => EntryRefusal::NotInOldestOpenYear,
            $this->entries->reversedOf($originalId, $reversal->id)->plus($reversal->amount)->cents > $original->amount->cents => EntryRefusal::ReversedTooMuch,
            default => null,
        };
    }

    /**
     * A reversal undoes what was entered where it was entered: its kind, accounts and category are
     * those of the other, switched off or not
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
        );
    }

    private function entry(string $id, EntryDataDTO $data, FiscalYear $year, ?string $reversesEntryId, ?string $createdBy): Entry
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
        );
    }

    /**
     * Whether its accounts and its category can be used; those it already had, switched off or not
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

        if ($entry->categoryId === null) {
            return null;
        }

        $category = $this->categories->find($entry->categoryId);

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
        return [...$this->accounts->names(), ...$this->categories->names()];
    }

    private function refuse(?EntryRefusal $refusal): void
    {
        if ($refusal instanceof EntryRefusal) {
            throw EntryRefusedException::because($refusal);
        }
    }
}
