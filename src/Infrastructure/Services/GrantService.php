<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\Services\GrantRemindersInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Exceptions\GrantLeavesMoneyException;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\AnnualAccountsRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\GrantBefore;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\MoneyLeftOver;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class GrantService implements GrantServiceInterface
{
    public function __construct(
        private GrantRepositoryInterface $grants,
        private ActivityRepositoryInterface $activities,
        private PendingRepositoryInterface $pendings,
        private FiscalYearRepositoryInterface $years,
        private AnnualAccountsRepositoryInterface $accounts,
        private ChangeLogInterface $changes,
        private GrantRemindersInterface $reminders,
        private AnnualAccountsCalculator $calculator,
        private TreasuryWriteLock $lock,
    ) {}

    public function create(GrantDataDTO $data, ?string $actorId): Grant
    {
        return DB::transaction(function () use ($data, $actorId): Grant {
            $this->lock->acquire();
            $grant = $this->grant(Str::uuid7()->toString(), $data);
            $this->refuse($this->takesNewThings($grant->activityId) ? null : GrantRefusal::ActivityUnavailable);
            $this->refuse($this->beforeRefusal($grant, new GrantBefore));
            $this->grants->save($grant);
            $this->refuseMoneyLeft($grant, $data);
            $this->changes->add(ChangeSubject::Grant, $grant->id, ChangeAction::Created, [], $actorId);

            return $grant;
        });
    }

    public function update(string $id, GrantDataDTO $data, string $read, ?string $actorId): Grant
    {
        return DB::transaction(function () use ($id, $data, $read, $actorId): Grant {
            // For itself: no entry is shared to it while its status changes
            $this->lock->acquire();
            $before = $this->find($id);
            $this->refuse(hash_equals($before->fingerprint(), $read) ? null : GrantRefusal::ChangedMeanwhile);
            $after = $this->grant($id, $data);
            $this->refuse($this->activityRefusal($before, $after) ?? $this->statusRefusal($after) ?? $this->beforeRefusal($after, $before->before));
            $changes = $before->changesTo($after, $this->names());
            // Whoever closed it took this already
            $taken = $before->status === GrantStatus::Closed && $after->status === GrantStatus::Closed ? $this->calculator->leftOverOf($id) : null;

            // Saved as it was: nothing to tell
            if ($changes !== []) {
                $this->grants->save($after);
                $this->refuseMoneyLeft($after, $data, $taken);
                $this->changes->add(ChangeSubject::Grant, $id, ChangeAction::Updated, $changes, $actorId);
                $this->settleReminders($before, $after);
            }

            return $after;
        });
    }

    public function delete(string $id, ?string $actorId): void
    {
        DB::transaction(function () use ($id, $actorId): void {
            $this->lock->acquire();
            $grant = $this->find($id);
            $this->refuse($this->deletionRefusal($id));
            $this->grants->delete($id);
            $this->changes->add(ChangeSubject::Grant, $id, ChangeAction::Deleted, $grant->changesTo(null, $this->names()), $actorId);
            $this->reminders->forget($id);
        });
    }

    public function deletionRefusal(string $id): ?GrantRefusal
    {
        return match (true) {
            ! $this->find($id)->before->isNothing() => GrantRefusal::HasBefore,
            default => $this->usesRefusal($id) ?? ($this->accounts->anyWithGrant($id) ? GrantRefusal::InAccounts : null),
        };
    }

    /**
     * It stays of its activity once an approved year counts on it, and goes on only while the
     * activity takes new things
     */
    private function activityRefusal(Grant $before, Grant $after): ?GrantRefusal
    {
        if ($after->activityId === $before->activityId) {
            return $before->status->isOver() && ! $after->status->isOver() && ! $this->takesNewThings($after->activityId)
                ? GrantRefusal::ActivityArchived
                : null;
        }

        return match (true) {
            $this->grants->countsInApprovedYear($before->id) => GrantRefusal::ActivityFixed,
            ! $this->takesNewThings($after->activityId) => GrantRefusal::ActivityUnavailable,
            default => null,
        };
    }

    /**
     * Whoever was reminded of a deadline that does not wait for them any more is not asked again
     */
    private function settleReminders(Grant $before, Grant $after): void
    {
        if ($before->status === GrantStatus::Granted && ($after->status !== GrantStatus::Granted || $after->justifyBy?->format('Y-m-d') !== $before->justifyBy?->format('Y-m-d'))) {
            $this->reminders->settle($after->id);
        }
    }

    private function statusRefusal(Grant $after): ?GrantRefusal
    {
        return $after->status->wasGranted() ? null : $this->usesRefusal($after->id);
    }

    private function usesRefusal(string $id): ?GrantRefusal
    {
        return match (true) {
            $this->grants->hasShares($id) => GrantRefusal::HasShares,
            $this->pendings->anyPaidByGrant($id) => GrantRefusal::HasPendings,
            default => null,
        };
    }

    /**
     * What there was before the first year is of a grant that was there by then, and what the opening had
     * of it is of no other
     */
    private function beforeRefusal(Grant $grant, GrantBefore $was): ?GrantRefusal
    {
        $pendings = [];

        // What was left of it stays of it once entries settle it: whatever they are, they say that they are of it
        foreach (array_diff($was->pendingIds, $grant->before->pendingIds) as $id) {
            if ($this->pendings->find($id)?->isLeftOfAGrant() === true && $this->pendings->isUsed($id)) {
                return GrantRefusal::PendingInUse;
            }
        }

        if ($grant->before->isNothing()) {
            return null;
        }

        $first = $this->years->first();

        if (! $first instanceof FiscalYear || $grant->grantedOn?->format('Y-m-d') >= $first->startsOn->format('Y-m-d')) {
            return GrantRefusal::NotBefore;
        }

        foreach ($grant->before->pendingIds as $id) {
            $pending = Str::isUuid($id) ? $this->pendings->find($id) : null;

            if (! $pending instanceof PendingItem || $pending->origin !== PendingOrigin::Opening || ! in_array($pending->grantId, [null, $grant->id], true)) {
                return GrantRefusal::PendingUnavailable;
            }

            $pendings[$id] = $pending;
        }

        return $this->saysMoreLeft($grant->before, $was, $pendings, $first) ? GrantRefusal::PendingOverLeft : null;
    }

    /**
     * Whether the opening had more to be paid of it than what was left, so there is something else in it.
     * What it had already is let be once the opening cannot be corrected: it is given up instead.
     *
     * @param  array<string, PendingItem>  $pendings  what the opening had of it, by id
     */
    private function saysMoreLeft(GrantBefore $before, GrantBefore $was, array $pendings, FiscalYear $first): bool
    {
        $sum = static fn (PendingDirection $direction): Money => Money::sum(array_values(array_map(
            static fn (PendingItem $pending): Money => $pending->amount,
            array_filter($pendings, static fn (PendingItem $pending): bool => $pending->direction === $direction),
        )));
        $toPay = $sum(PendingDirection::Payable);
        $isNew = array_any($pendings, static fn (PendingItem $pending): bool => $pending->direction === PendingDirection::Payable && ! in_array($pending->id, $was->pendingIds, true));

        return $toPay->isPositive() && ($isNew || $first->isOpen()) && $toPay->cents > $before->left($sum(PendingDirection::Receivable))->cents;
    }

    /**
     * Nobody closes one with money left over without having been told how much, nor leaves more in one
     * closed. Asked once it is stored, so it is of what is being saved and not of what there was;
     * refused, nothing of it stays.
     *
     * @param  MoneyLeftOver|null  $taken  what there was already, of one that was closed
     *
     * @throws GrantLeavesMoneyException
     */
    private function refuseMoneyLeft(Grant $grant, GrantDataDTO $data, ?MoneyLeftOver $taken = null): void
    {
        if ($grant->status !== GrantStatus::Closed) {
            return;
        }

        $left = $this->calculator->leftOverOf($grant->id);

        if (($taken instanceof MoneyLeftOver ? $left->exceeds($taken) : ! $left->isNothing()) && $data->acceptedLeft?->sameAs($left) !== true) {
            throw GrantLeavesMoneyException::with($left);
        }
    }

    /**
     * @return array<string, string>
     */
    private function names(): array
    {
        return [...$this->activities->names(), ...$this->pendings->names()];
    }

    private function takesNewThings(string $activityId): bool
    {
        $activity = $this->activities->find($activityId);

        return $activity instanceof Activity && ! $activity->isArchived;
    }

    private function grant(string $id, GrantDataDTO $data): Grant
    {
        $this->refuse($data->status->wasGranted() || $data->before->isNothing() ? null : GrantRefusal::HasBefore);

        return new Grant(
            id: $id,
            granter: $data->granter,
            reference: $data->reference,
            activityId: $data->activityId,
            status: $data->status,
            purpose: $data->purpose,
            requested: $data->requested,
            granted: $data->granted,
            grantedOn: $data->grantedOn,
            runsFrom: $data->runsFrom,
            runsUntil: $data->runsUntil,
            justifyBy: $data->justifyBy,
            report: $data->report,
            notes: $data->notes,
            before: $data->before,
        );
    }

    private function find(string $id): Grant
    {
        return $this->grants->find($id) ?? throw GrantNotFoundException::withId($id);
    }

    private function refuse(?GrantRefusal $refusal): void
    {
        if ($refusal instanceof GrantRefusal) {
            throw GrantRefusedException::because($refusal);
        }
    }
}
