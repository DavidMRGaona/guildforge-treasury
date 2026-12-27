<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\Services\RecordRetentionInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Archives\VoucherArchiveWatch;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

/**
 * Writes on the entries themselves: the services would refuse an approved year, and would keep in the
 * history the very data that goes.
 */
final readonly class RecordRetention implements RecordRetentionInterface
{
    /** Entries of each transaction: whoever writes in the treasury waits for one at most */
    public const int BATCH = 100;

    /** Changes of deleted entries of each transaction */
    private const int CHANGES = 500;

    /** What of a change goes; the vouchers whole, as they do */
    private const array FIELDS = ['counterparty', 'notes', 'voucher_file', 'voucher_url', 'voucher_document_number', 'voucher_issued_on', 'voucher_issuer_tax_id'];

    /** What a change says in their place, once */
    private const string FORGOTTEN = 'forgotten';

    public function __construct(
        private RetentionPolicyInterface $retention,
        private TimezoneServiceInterface $timezone,
        private TreasuryBalancesInterface $balances,
        private VoucherRepositoryInterface $vouchers,
        private VoucherArchiveWatch $archives,
        private TreasuryWriteLock $lock,
    ) {}

    public function forgetOld(): int
    {
        $before = $this->period()?->before(now()->toImmutable());

        if (! $before instanceof DateTimeImmutable) {
            return 0;
        }

        $forgotten = 0;
        $years = $this->approvedBefore($before);

        foreach ($years as $year) {
            do {
                $some = DB::transaction(fn (): int => $this->forgetSomeOf($year, $before));
                $forgotten += $some;
            } while ($some === self::BATCH);
        }

        $last = $years->last();

        // Years are approved in order, so everything until the end of the last one is over
        if ($last instanceof TreasuryFiscalYearModel) {
            DB::transaction(fn () => $this->forgetWhatNeverGotIn($last->ends_on->format('Y-m-d'), $before));
        }

        $this->forgetDeletedEntries($before);

        if ($forgotten > 0) {
            Log::info('Suppliers and vouchers of the treasury deleted at the end of their period', ['entries' => $forgotten]);
        }

        return $forgotten;
    }

    public function endsOn(string $fiscalYearId): ?DateTimeImmutable
    {
        $approved = $this->approvals()->where('fiscal_year_id', $fiscalYearId)->first(['id', 'approved_at'])?->approved_at;

        return $approved === null ? null : $this->period()?->after($approved->toImmutable());
    }

    private function period(): ?RetentionPeriod
    {
        try {
            return $this->retention->period(RetentionPeriodKey::AccountingRecords);
        } catch (RetentionPolicyUnavailableException) {
            // Already warned about by the reader, once a day
            return null;
        }
    }

    /**
     * @return Builder<TreasuryAnnualAccountsModel>
     */
    private function approvals(): Builder
    {
        return TreasuryAnnualAccountsModel::query()
            ->whereIn('fiscal_year_id', TreasuryFiscalYearModel::query()->where('status', FiscalYearStatus::Approved->value)->select('id'))
            ->whereNotNull('approved_at');
    }

    /**
     * @return Collection<int, TreasuryFiscalYearModel>
     */
    private function approvedBefore(DateTimeImmutable $before): Collection
    {
        return TreasuryFiscalYearModel::query()
            ->whereIn('id', $this->approvals()->where('approved_at', '<', $this->timezone->toStorage($before))->select('fiscal_year_id'))
            ->orderBy('position')
            ->get();
    }

    /**
     * What keeps an entry is looked at with the treasury held, so no grant is opened again nor any loan
     * written meanwhile. The entries are held too: whoever changes the vouchers of one holds only that one.
     */
    private function forgetSomeOf(TreasuryFiscalYearModel $year, DateTimeImmutable $before): int
    {
        $this->lock->acquire();
        $entries = $this->notWaiting(TreasuryEntryModel::query()->where('fiscal_year_id', $year->id)->whereNull('forgotten_at'), $before)
            ->orderBy('id')
            ->limit(self::BATCH)
            ->lockForUpdate()
            ->get();

        foreach ($entries as $entry) {
            $had = count($this->vouchers->of($entry->id)->vouchers);
            $hadNothing = $had === 0 && $entry->counterparty === null && $entry->notes === null;

            if ($had > 0) {
                $this->vouchers->replace($entry->id, new VoucherList);
            }

            // Nobody changed the entry: when it was last written stays
            $entry->timestamps = false;
            $entry->forceFill([
                'counterparty' => null,
                // A reversal has to say why
                'notes' => $entry->reverses_entry_id === null ? null : (string) __('treasury::personal_data.retention.placeholder'),
                'forgotten_at' => now(),
                'forgotten_vouchers' => $hadNothing ? null : $had,
            ])->save();
        }

        if ($entries->isNotEmpty()) {
            $this->forgetIn($this->changesOfEntries()->whereIn('subject_id', $entries->modelKeys())->get());
            $this->archives->changed();
        }

        return $entries->count();
    }

    /**
     * @param  Builder<TreasuryEntryModel>  $entries
     * @return Builder<TreasuryEntryModel>
     */
    private function notWaiting(Builder $entries, DateTimeImmutable $before): Builder
    {
        $grants = $this->grantsStillToAnswerFor($before);
        $ids = $grants->modelKeys();
        $activities = $grants->pluck('activity_id')->unique()->values()->all();
        $owed = array_keys(array_filter($this->balances->equity(), static fn (Money $left): bool => $left->cents !== 0));
        $ofThem = static fn (Builder $pendings): Builder => $pendings->whereIn('grant_id', $ids)->orWhereIn('activity_id', $activities);

        return $entries
            ->whereNot(static fn (Builder $waiting): Builder => $waiting
                // Null in a transfer, which would leave it out of both sides
                ->whereNotNull('category_id')
                ->whereIn('category_id', $owed))
            ->whereNot(static fn (Builder $waiting): Builder => $waiting
                ->whereNotNull('activity_id')
                ->whereIn('activity_id', $activities))
            ->whereDoesntHave('grantShares', static fn (Builder $shares): Builder => $shares->whereIn('grant_id', $ids))
            ->whereDoesntHave('pending', $ofThem)
            ->whereDoesntHave('reversed.pending', $ofThem);
    }

    /**
     * Those that are not closed, and those that had to be justified less than the period ago. One that
     * does not say until when counts from the end of what it paid for, or from the day it was granted.
     *
     * @return Collection<int, TreasuryGrantModel>
     */
    private function grantsStillToAnswerFor(DateTimeImmutable $before): Collection
    {
        $day = $this->timezone->toDisplay($before)->format('Y-m-d');

        return TreasuryGrantModel::query()
            ->whereIn('status', GrantStatus::awarded())
            ->get()
            ->filter(static fn (TreasuryGrantModel $grant): bool => ! GrantStatus::from($grant->status)->isOver()
                || ($grant->justify_by ?? $grant->runs_until ?? $grant->granted_on)?->format('Y-m-d') >= $day);
    }

    /**
     * What is of those days and in no entry: the texts of the bank nobody dealt with, and the vouchers that
     * wait with a payment, also one of before the first year. These not until they have waited as long:
     * a payment may be said to be of an old day today.
     */
    private function forgetWhatNeverGotIn(string $until, DateTimeImmutable $before): void
    {
        $this->lock->acquire();

        TreasuryStatementLineModel::query()
            ->whereNot(static fn (Builder $silent): Builder => $silent->whereNull('text')->whereNull('discard_note'))
            ->whereDate('occurred_on', '<=', $until)
            ->update(['text' => null, 'discard_note' => null]);

        TreasuryVoucherModel::query()
            ->whereHas('payment', static fn (Builder $payments): Builder => $payments->whereDate('paid_on', '<=', $until))
            ->whereNotIn('payment_id', TreasuryVoucherModel::query()->whereNotNull('payment_id')->where('updated_at', '>=', $this->timezone->toStorage($before))->select('payment_id'))
            ->pluck('payment_id')
            ->unique()
            ->each(fn (?string $paymentId): array => $this->vouchers->dropKept((string) $paymentId));
    }

    /**
     * An entry that was deleted is in no accounts: what the history says of it goes by the day it was
     * written, and never what the last approval may still be asked about
     */
    private function forgetDeletedEntries(DateTimeImmutable $before): void
    {
        $approved = $this->approvals()->latest('approved_at')->first(['id', 'approved_at'])?->approved_at?->toImmutable();

        if (! $approved instanceof DateTimeImmutable) {
            return;
        }

        $last = null;

        do {
            $changes = DB::transaction(function () use ($before, $approved, $last): Collection {
                // Read and written with the treasury held, or a name taken out meanwhile would come back
                $this->lock->acquire();
                $changes = $this->changesOfEntries()
                    ->where('created_at', '<', $this->timezone->toStorage(min($before, $approved)))
                    ->whereNotIn('subject_id', TreasuryEntryModel::query()->select('id'))
                    ->when($last !== null, static fn (Builder $query): Builder => $query->where('id', '>', $last))
                    ->orderBy('id')
                    ->limit(self::CHANGES)
                    ->lockForUpdate()
                    ->get();
                $this->forgetIn($changes);

                return $changes;
            });
            $last = $changes->last()?->id;
        } while ($changes->count() === self::CHANGES);
    }

    /**
     * @return Builder<TreasuryChangeModel>
     */
    private function changesOfEntries(): Builder
    {
        return TreasuryChangeModel::query()->where('subject_type', ChangeSubject::Entry->value);
    }

    /**
     * @param  Collection<int, TreasuryChangeModel>  $changes
     */
    private function forgetIn(Collection $changes): void
    {
        foreach ($changes as $change) {
            $kept = array_values(array_filter($change->changes, static fn (array $field): bool => ! in_array($field['field'], self::FIELDS, true)));

            if (count($kept) < count($change->changes)) {
                $change->update(['changes' => [...$kept, ['field' => self::FORGOTTEN, 'name' => null, 'from' => null, 'to' => null]]]);
            }
        }
    }
}
