<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\GrantDataDTO;
use Modules\Treasury\Application\Services\GrantRemindersInterface;
use Modules\Treasury\Application\Services\GrantServiceInterface;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\GrantRefusal;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\Exceptions\GrantRefusedException;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class GrantService implements GrantServiceInterface
{
    public function __construct(
        private GrantRepositoryInterface $grants,
        private ActivityRepositoryInterface $activities,
        private PendingRepositoryInterface $pendings,
        private ChangeLogInterface $changes,
        private GrantRemindersInterface $reminders,
        private TreasuryWriteLock $lock,
    ) {}

    public function create(GrantDataDTO $data, ?string $actorId): Grant
    {
        return DB::transaction(function () use ($data, $actorId): Grant {
            $this->lock->acquire();
            $grant = $this->grant(Str::uuid7()->toString(), $data);
            $this->refuse($this->takesNewThings($grant->activityId) ? null : GrantRefusal::ActivityUnavailable);
            $this->grants->save($grant);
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
            $this->refuse($this->activityRefusal($before, $after) ?? $this->statusRefusal($after));
            $changes = $before->changesTo($after, $this->activities->names());

            // Saved as it was: nothing to tell
            if ($changes !== []) {
                $this->grants->save($after);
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
            $this->changes->add(ChangeSubject::Grant, $id, ChangeAction::Deleted, $grant->changesTo(null, $this->activities->names()), $actorId);
            $this->reminders->forget($id);
        });
    }

    public function deletionRefusal(string $id): ?GrantRefusal
    {
        $this->find($id);

        return $this->usesRefusal($id);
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
            $this->grants->hasSharesInApprovedYear($before->id) => GrantRefusal::ActivityFixed,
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
            $this->pendings->anyOfGrant($id) => GrantRefusal::HasPendings,
            default => null,
        };
    }

    private function takesNewThings(string $activityId): bool
    {
        $activity = $this->activities->find($activityId);

        return $activity instanceof Activity && ! $activity->isArchived;
    }

    private function grant(string $id, GrantDataDTO $data): Grant
    {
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
