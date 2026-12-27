<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\Services\PaymentReaderInterface;
use App\Domain\Payments\PaymentNotice;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\PlacementDTO;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\SourcePayment;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\PaymentRefusal;
use Modules\Treasury\Domain\Enums\PaymentState;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Enums\WaitReason;
use Modules\Treasury\Domain\Exceptions\PaymentNotFoundException;
use Modules\Treasury\Domain\Exceptions\PaymentRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\Repositories\SourcePaymentRepositoryInterface;
use Modules\Treasury\Domain\Repositories\VoucherRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\PaymentTerms;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentSourceModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

/**
 * Locks, always in this order: the treasury (shared, as every entry), the payment, its entry and what
 * that settles of something pending. The source is asked with the payment locked, so nobody writes what they read before somebody else did.
 */
final readonly class PaymentFollower implements PaymentFollowerInterface
{
    public function __construct(
        private SourcePaymentRepositoryInterface $payments,
        private EntryRepositoryInterface $entries,
        private VoucherRepositoryInterface $vouchers,
        private FiscalYearRepositoryInterface $years,
        private AccountRepositoryInterface $accounts,
        private CategoryRepositoryInterface $categories,
        private ActivityRepositoryInterface $activities,
        private ChangeLogInterface $changes,
        private PaymentPlacement $placement,
        private UsualCategories $usualCategories,
        private PendingRepositoryInterface $pendings,
        private PendingSettling $settling,
        private PaymentReaderInterface $reader,
        private TreasuryWriteLock $lock,
    ) {}

    public function settle(string $sourceType, string $sourceId): bool
    {
        $this->haveTheCategory();

        try {
            DB::transaction(function () use ($sourceType, $sourceId): void {
                $this->lock->share();

                if (TreasuryPaymentSourceModel::query()->whereKey($sourceType)->doesntExist()) {
                    return;
                }

                $payment = $this->payments->lock($sourceType, $sourceId);
                // Before asking: one written meanwhile is not forgotten, and has its own turn
                $noted = $this->payments->noted($sourceType, $sourceId);
                $terms = $this->ask($payment);

                $isDone = match (true) {
                    $terms instanceof PaymentTerms => $this->follow($payment, $terms),
                    in_array(PaymentNotice::Withdrawn, $noted, true) => $this->annulled($payment, ChangeAction::Annulled, null),
                    default => $this->lost($payment),
                };

                if ($isDone) {
                    $this->payments->forgetNotices(array_keys($noted));
                }
            });
        } catch (PaymentRefusedException) {
            // Its source cannot be read: nothing is known, so nothing is left written
            return false;
        }

        return true;
    }

    public function keep(string $paymentId, ?string $actorId): void
    {
        DB::transaction(function () use ($paymentId, $actorId): void {
            $this->lock->share();
            $payment = $this->unavailable($paymentId);
            $payment->keep(now()->toDateTimeImmutable());
            $this->payments->save($payment);
            $entry = $this->entries->lockOfPayment($payment->id);

            if ($entry instanceof Entry) {
                $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::Kept, [], $actorId);
            }
        });
    }

    public function annul(string $paymentId, ?string $actorId): void
    {
        $payment = $this->payments->find($paymentId) ?? throw PaymentNotFoundException::withId($paymentId);

        try {
            DB::transaction(function () use ($paymentId, $actorId): void {
                $this->lock->share();
                $payment = $this->unavailable($paymentId);

                if ($this->ask($payment) instanceof PaymentTerms) {
                    throw PaymentRefusedException::because(PaymentRefusal::StillPaid);
                }

                if (! $this->annulled($payment, ChangeAction::AnnulledByHand, $actorId)) {
                    throw PaymentRefusedException::because(PaymentRefusal::NoOpenYear);
                }
            });
        } catch (PaymentRefusedException $refused) {
            if ($refused->reason === PaymentRefusal::StillPaid) {
                $this->settle($payment->sourceType, $payment->sourceId);
            }

            throw $refused;
        }
    }

    public function dropVouchers(string $paymentId, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($paymentId, $read, $actorId): void {
            $this->lock->share();
            $payment = $this->locked($paymentId);
            $waiting = $this->vouchers->keptWith($payment->id);

            if ($waiting->vouchers === [] || ! hash_equals($waiting->fingerprint(), $read)) {
                throw PaymentRefusedException::because(PaymentRefusal::VouchersChanged);
            }

            $this->dropKept($payment, ChangeAction::VouchersDeleted, $actorId);
        });
    }

    public function takeOutOf(string $fiscalYearId, ?string $actorId): void
    {
        // Each entry first and then its vouchers, as whoever writes them does
        foreach ($this->entries->lockAutomaticIn($fiscalYearId) as $entry) {
            $payment = $this->payments->find((string) $entry->paymentId);
            $terms = $payment?->terms;

            if ($payment instanceof SourcePayment && $terms instanceof PaymentTerms) {
                $this->takeOut($payment, $entry, ChangeAction::TakenOut, $actorId);
                $payment->waitWith($terms, WaitReason::FiscalYear);
                $this->payments->save($payment);
            }
        }
    }

    /**
     * Its source has it, whatever was announced
     */
    private function follow(SourcePayment $payment, PaymentTerms $terms): bool
    {
        $payment->beBack();
        $entry = $this->entries->lockOfPayment($payment->id);

        match (true) {
            ! $entry instanceof Entry || ! $payment->terms instanceof PaymentTerms => $this->enter($payment, $terms),
            $payment->terms->equals($terms) => $payment->follow($terms),
            $this->isApproved($entry) => $this->correct($payment, $payment->terms, $entry, $terms),
            default => $this->change($payment, $payment->terms, $entry, $terms),
        };

        $this->payments->save($payment);

        return true;
    }

    /**
     * Its source annulled it and has it no more
     *
     * @return bool false while no year takes what undoes it
     */
    private function annulled(SourcePayment $payment, ChangeAction $action, ?string $actorId): bool
    {
        if ($payment->state === PaymentState::Unread) {
            $this->payments->forget($payment->id);

            return true;
        }

        $entry = $this->entries->lockOfPayment($payment->id);

        if ($entry instanceof Entry && $this->isApproved($entry)) {
            $year = $this->placement->openYear();

            if (! $year instanceof FiscalYear) {
                $payment->waitToBeAnnulled();
                $this->payments->save($payment);

                return false;
            }

            $this->undo($entry, $year, $actorId);
            $payment->remember($entry);
        } elseif ($entry instanceof Entry) {
            $this->takeOut($payment, $entry, $action, $actorId);
        }

        // Those of an entry it had before, if it was waiting: it will not come back for them
        $this->dropKept($payment, $action, $actorId);
        $payment->annul();
        $this->payments->save($payment);

        return true;
    }

    /**
     * Its source has it no more and never said it was annulled: the money was received, so the
     * ledger says it, and somebody looks at it
     */
    private function lost(SourcePayment $payment): bool
    {
        if ($payment->state === PaymentState::Unread) {
            $this->payments->forget($payment->id);

            return true;
        }

        if ($payment->state === PaymentState::Annulled || $payment->state === PaymentState::BeforeStart) {
            return true;
        }

        $entry = $this->entries->lockOfPayment($payment->id);

        if (! $entry instanceof Entry && $payment->terms instanceof PaymentTerms) {
            $this->enter($payment, $payment->terms);
            $entry = $this->entries->lockOfPayment($payment->id);
        }

        if ($entry instanceof Entry && $payment->terms instanceof PaymentTerms) {
            // A change that waited for a year is not known to be true any more: the entry stays as it is
            $payment->follow($payment->terms);
        }

        if ($payment->lose(now()->toDateTimeImmutable()) && $entry instanceof Entry) {
            $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::SourceLost, [], null);
        }

        $this->payments->save($payment);

        return true;
    }

    /**
     * An entry for one that has none in force, or what it waits for
     *
     * @param  Entry|null  $like  the one it takes the place of, which says what somebody chose for it
     * @param  string|null  $accountId  the one it had, when it is not the one of its method
     */
    private function enter(SourcePayment $payment, PaymentTerms $terms, ?Entry $like = null, ?string $accountId = null): void
    {
        $place = $this->placement->of($terms, $accountId);

        if (! $place->year instanceof FiscalYear || ! $place->day instanceof DateTimeImmutable || $place->accountId === null) {
            if ($like instanceof Entry) {
                $payment->remember($like);
            }

            $place->waitsFor instanceof WaitReason ? $payment->waitWith($terms, $place->waitsFor) : $payment->beBeforeStart($terms);

            return;
        }

        $entry = new Entry(
            id: Str::uuid7()->toString(),
            fiscalYearId: $place->year->id,
            kind: EntryKind::Income,
            occurredOn: $place->day,
            accountId: $place->accountId,
            amount: $terms->amount,
            concept: $terms->concept,
            categoryId: $like->categoryId ?? $this->categories->reserved(ReservedCategory::MembershipFees)?->id,
            notes: $place->isMoved ? $this->movedNote($terms) : null,
            activityId: $like?->activityId,
            paymentId: $payment->id,
            settles: match (true) {
                $like instanceof Entry => $this->settling->following($like, $terms->amount, $place->year, null),
                $payment->settledPendingId !== null => $this->settling->again($payment->settledPendingId, $payment->settledWhole, EntryKind::Income, $terms->amount, $place->year),
                default => null,
            },
        );

        $this->entries->save($entry);
        $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::Entered, new VoucherList()->changesTo($this->vouchers->giveBack($payment->id, $entry->id)), null);
        $this->years->outdate($place->year->id);
        $payment->enter($terms, $this->placement->accountFor($terms->method) ?? $place->accountId);
    }

    /**
     * Its entry, in a year not approved yet, says what the source says now
     */
    private function change(SourcePayment $payment, PaymentTerms $before, Entry $entry, PaymentTerms $terms): void
    {
        $accountId = $this->accountAfter($payment, $before, $entry, $terms);
        $place = $this->placeAfter($before, $entry, $terms, $accountId);

        if (! $place->year instanceof FiscalYear || ! $place->day instanceof DateTimeImmutable) {
            $this->takeOut($payment, $entry, ChangeAction::TakenOut, null);
            $place->waitsFor instanceof WaitReason ? $payment->waitWith($terms, $place->waitsFor) : $payment->beBeforeStart($terms);

            return;
        }

        $after = new Entry(
            id: $entry->id,
            fiscalYearId: $place->year->id,
            kind: $entry->kind,
            occurredOn: $place->day,
            accountId: $accountId,
            amount: $terms->amount,
            concept: $terms->concept,
            categoryId: $entry->categoryId,
            notes: $before->isOfDay($terms) ? $entry->notes : $this->notesAfter($before, $entry, $terms, $place->isMoved),
            activityId: $entry->activityId,
            paymentId: $entry->paymentId,
            settles: $this->settling->following($entry, $terms->amount, $place->year, $entry->id),
        );
        $changes = $entry->changesTo($after, $this->names());

        if ($changes !== []) {
            $this->entries->save($after);
            $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::Followed, $changes, null);
        }

        if ($entry->amount->cents !== $after->amount->cents || $entry->accountId !== $accountId || $entry->fiscalYearId !== $after->fiscalYearId || $entry->occurredOn != $after->occurredOn) {
            $this->years->outdate($entry->fiscalYearId);
            $this->years->outdate($after->fiscalYearId);
        }

        $payment->enter($terms, $this->assignedAfter($payment, $entry, $accountId));
    }

    /**
     * Where it is already, unless its own day is another: one moved here from an approved year is not
     * looked a place for again, and nothing but its amount can take it out
     */
    private function placeAfter(PaymentTerms $before, Entry $entry, PaymentTerms $terms, string $accountId): PlacementDTO
    {
        $year = $before->isOfDay($terms) ? $this->years->find($entry->fiscalYearId) : null;

        return match (true) {
            ! $year instanceof FiscalYear => $this->placement->of($terms, $accountId),
            $terms->amount->cents > Entry::MAX_CENTS => PlacementDTO::waiting(WaitReason::Cap),
            default => PlacementDTO::on($entry->occurredOn, $year, $accountId, isMoved: false),
        };
    }

    /**
     * The note that says its day says the new one, or goes with it; what somebody wrote stays
     */
    private function notesAfter(PaymentTerms $before, Entry $entry, PaymentTerms $terms, bool $isMoved): ?string
    {
        $isAutomatic = $entry->notes === null || $entry->notes === $this->movedNote($before);

        return match (true) {
            ! $isAutomatic => $entry->notes,
            $isMoved => $this->movedNote($terms),
            default => null,
        };
    }

    /**
     * Its entry is in an approved year, which never changes: what is not true any more is undone and
     * said again in the oldest open one. Another day or concept changes no figure, so its history
     * says it and nothing else does.
     */
    private function correct(SourcePayment $payment, PaymentTerms $before, Entry $entry, PaymentTerms $terms): void
    {
        $accountId = $this->accountAfter($payment, $before, $entry, $terms);

        if ($entry->amount->cents === $terms->amount->cents && $entry->accountId === $accountId) {
            $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::Followed, $before->changesTo($terms), null);
            $payment->follow($terms);

            return;
        }

        $year = $this->placement->openYear();

        if (! $year instanceof FiscalYear) {
            // Once: every pass tries it again
            if ($payment->state !== PaymentState::Waiting) {
                $this->changes->add(ChangeSubject::Entry, $entry->id, ChangeAction::ChangeWaits, $before->changesTo($terms), null);
            }

            $payment->waitToChange($terms);

            return;
        }

        $assigned = $this->assignedAfter($payment, $entry, $accountId);
        $this->undo($entry, $year, null);
        $this->enter($payment, $terms, $entry, $accountId);

        if ($payment->state === PaymentState::Entered) {
            $payment->enter($terms, $assigned);
        }
    }

    /**
     * The one its method has now, unless somebody chose another or the method is the same
     */
    private function accountAfter(SourcePayment $payment, PaymentTerms $before, Entry $entry, PaymentTerms $terms): string
    {
        $isChosen = $entry->accountId !== $payment->accountId;

        return $isChosen || $before->method === $terms->method
            ? $entry->accountId
            : $this->placement->accountFor($terms->method) ?? $entry->accountId;
    }

    /**
     * The one its method gives it, to tell whether somebody chooses another: the one it has, unless
     * somebody had chosen it already
     */
    private function assignedAfter(SourcePayment $payment, Entry $entry, string $accountId): ?string
    {
        return $entry->accountId === $payment->accountId ? $accountId : $payment->accountId;
    }

    /**
     * A reversal of the whole entry, on the first day of the year: what was wrong was wrong already
     * when it began, and so every balance of it is right
     */
    private function undo(Entry $entry, FiscalYear $year, ?string $actorId): void
    {
        $reversal = new Entry(
            id: Str::uuid7()->toString(),
            fiscalYearId: $year->id,
            kind: $entry->kind,
            occurredOn: $year->startsOn,
            accountId: $entry->accountId,
            amount: $entry->amount,
            concept: Str::limit($this->text('entries.reversal.concept', ['concept' => $entry->concept]), Entry::CONCEPT_MAX_LENGTH - 1, '…'),
            categoryId: $entry->categoryId,
            notes: $this->text($actorId === null ? 'payments.notes.reversal' : 'payments.notes.reversal_by_hand', ['day' => $entry->occurredOn->format('d/m/Y')]),
            reversesEntryId: $entry->id,
            createdBy: $actorId,
            activityId: $entry->activityId,
            paymentId: $entry->paymentId,
            settles: $this->settling->undone($entry, $entry->amount, $entry->grants),
        );
        $this->entries->save($reversal);
        $this->changes->add(ChangeSubject::Entry, $reversal->id, $actorId === null ? ChangeAction::Entered : ChangeAction::Created, [], $actorId);
    }

    /**
     * Annulled, its vouchers go with it. Only waiting, somebody's papers are not lost because its
     * source says another day: they wait too, and are of the entry it has when it comes back.
     */
    private function takeOut(SourcePayment $payment, Entry $entry, ChangeAction $action, ?string $actorId): void
    {
        if ($action === ChangeAction::TakenOut) {
            $waiting = $this->vouchers->keepFor($payment->id, $entry->id);
            // Not as if they were deleted: what each one says is told when that happens, or when it comes back
            $vouchers = $waiting === 0 ? [] : [new FieldChange('vouchers_waiting', null, (string) $waiting)];
        } else {
            $vouchers = $this->vouchers->of($entry->id)->changesTo(new VoucherList);
            $this->vouchers->replace($entry->id, new VoucherList);
        }

        $this->entries->delete($entry->id);
        $this->changes->add(ChangeSubject::Entry, $entry->id, $action, [...$entry->changesTo(null, $this->names()), ...$vouchers], $actorId);
        $this->years->outdate($entry->fiscalYearId);
        $payment->remember($entry);
    }

    /**
     * What its source says of it now; null when it has it no more
     *
     * @throws PaymentRefusedException when it cannot be read
     */
    private function ask(SourcePayment $payment): ?PaymentTerms
    {
        $result = $this->reader->payment($payment->sourceType, $payment->sourceId);

        if (! $result->isRead()) {
            throw PaymentRefusedException::because(PaymentRefusal::SourceUnreadable);
        }

        return $result->payment instanceof PaymentDTO ? PaymentPlacement::termsOf($result->payment) : null;
    }

    private function unavailable(string $paymentId): SourcePayment
    {
        $payment = $this->locked($paymentId);

        return $payment->isUnavailable() ? $payment : throw PaymentRefusedException::because(PaymentRefusal::NotUnavailable);
    }

    private function locked(string $paymentId): SourcePayment
    {
        $found = $this->payments->find($paymentId) ?? throw PaymentNotFoundException::withId($paymentId);

        return $this->payments->lock($found->sourceType, $found->sourceId);
    }

    /**
     * Told in the history of the entry they were of
     */
    private function dropKept(SourcePayment $payment, ChangeAction $action, ?string $actorId): void
    {
        foreach ($this->vouchers->dropKept($payment->id) as $entryId => $vouchers) {
            $this->changes->add(ChangeSubject::Entry, $entryId, $action, $vouchers->changesTo(new VoucherList), $actorId);
        }
    }

    private function isApproved(Entry $entry): bool
    {
        return $this->years->find($entry->fiscalYearId)?->status === FiscalYearStatus::Approved;
    }

    /**
     * The one of the fees is created when the module is first enabled; if that failed, now
     */
    private function haveTheCategory(): void
    {
        if (! $this->categories->reserved(ReservedCategory::MembershipFees) instanceof Category) {
            $this->usualCategories->create();
        }
    }

    private function movedNote(PaymentTerms $terms): string
    {
        return $this->text('payments.notes.moved', ['day' => $terms->paidOn->format('d/m/Y')]);
    }

    /**
     * @return array<string, string>
     */
    private function names(): array
    {
        return [...$this->accounts->names(), ...$this->categories->names(), ...$this->activities->names(), ...$this->pendings->names()];
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function text(string $key, array $replace): string
    {
        return (string) __('treasury::messages.'.$key, $replace);
    }
}
