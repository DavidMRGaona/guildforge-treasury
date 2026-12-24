<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Linking\Contracts\LinkableRecordSourceInterface;
use App\Application\Linking\DTOs\LinkableRecordDTO;
use App\Application\Linking\Services\LinkableRecordLookupInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\ActivityDataDTO;
use Modules\Treasury\Application\Services\ActivityServiceInterface;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Enums\ActivityRefusal;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\ActivityRefusedException;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\RecordLink;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class ActivityService implements ActivityServiceInterface
{
    public function __construct(
        private ActivityRepositoryInterface $activities,
        private EntryRepositoryInterface $entries,
        private BudgetRepositoryInterface $budgets,
        private GrantRepositoryInterface $grants,
        private PendingRepositoryInterface $pendings,
        private ChangeLogInterface $changes,
        private LinkableRecordLookupInterface $records,
        private TreasuryWriteLock $lock,
    ) {}

    public function create(ActivityDataDTO $data, ?string $actorId): Activity
    {
        $this->refuse($this->linkRefusal($data->link, null, $actorId));

        return DB::transaction(function () use ($data, $actorId): Activity {
            $this->lock->acquire();
            $activity = $this->save($this->activity(Str::uuid7()->toString(), $data), null);
            $this->changes->add(ChangeSubject::Activity, $activity->id, ChangeAction::Created, [], $actorId);

            return $activity;
        });
    }

    public function update(string $id, ActivityDataDTO $data, string $read, ?string $actorId): Activity
    {
        // Another part of the site answers about the link, so nobody waits for it with the lock taken.
        // What was read is compared before, so the link somebody changed is not told as the reason,
        // and again with the lock
        $now = $this->find($id);
        $this->refuse($this->changeRefusal($now, $read) ?? $this->linkRefusal($data->link, $now->link, $actorId));

        return DB::transaction(function () use ($id, $data, $read, $actorId): Activity {
            $this->lock->acquire();
            $before = $this->find($id);
            $this->refuse($this->changeRefusal($before, $read));
            $after = $this->activity($id, $data);
            $changes = $before->changesTo($after);

            // Saved as it was: nothing to tell
            if ($changes !== []) {
                $this->save($after, $id);
                $this->changes->add(ChangeSubject::Activity, $id, ChangeAction::Updated, $changes, $actorId);
            }

            return $after;
        });
    }

    public function archive(string $id, ?string $actorId): void
    {
        $this->setArchived($id, true, $actorId);
    }

    public function recover(string $id, ?string $actorId): void
    {
        $this->setArchived($id, false, $actorId);
    }

    public function delete(string $id, ?string $actorId): void
    {
        DB::transaction(function () use ($id, $actorId): void {
            $this->lock->acquire();
            $activity = $this->find($id);
            $this->refuse($this->deletionRefusal($id));
            $this->activities->delete($id);
            $this->changes->add(ChangeSubject::Activity, $id, ChangeAction::Deleted, $activity->changesTo(null), $actorId);
        });
    }

    public function deletionRefusal(string $id): ?ActivityRefusal
    {
        $this->find($id);

        return match (true) {
            $this->entries->anyInActivity($id) => ActivityRefusal::HasEntries,
            $this->budgets->anyOf(BudgetOwner::activity($id)) => ActivityRefusal::HasBudget,
            $this->grants->anyOfActivity($id) => ActivityRefusal::HasGrants,
            $this->pendings->anyOfActivity($id) => ActivityRefusal::HasPendings,
            default => null,
        };
    }

    private function setArchived(string $id, bool $isArchived, ?string $actorId): void
    {
        DB::transaction(function () use ($id, $isArchived, $actorId): void {
            $this->lock->acquire();
            $activity = $this->find($id);

            if ($activity->isArchived !== $isArchived) {
                $this->refuse($isArchived && $this->grants->anyOpenOfActivity($id) ? ActivityRefusal::HasOpenGrants : null);
                $this->activities->save($activity->withArchived($isArchived));
                $this->changes->add(ChangeSubject::Activity, $id, $isArchived ? ChangeAction::Archived : ChangeAction::Recovered, [], $actorId);
            }
        });
    }

    private function changeRefusal(Activity $activity, string $read): ?ActivityRefusal
    {
        return match (true) {
            $activity->isArchived => ActivityRefusal::Archived,
            ! hash_equals($activity->fingerprint(), $read) => ActivityRefusal::ChangedMeanwhile,
            default => null,
        };
    }

    /**
     * A record is linked by whoever may see it; the one it had already stays, whatever became of it
     */
    private function linkRefusal(?RecordLink $link, ?RecordLink $had, ?string $actorId): ?ActivityRefusal
    {
        return ! $link instanceof RecordLink || $link->sameAs($had) || $this->records->find($link->type, $link->id, $actorId ?? LinkableRecordSourceInterface::VISITOR) instanceof LinkableRecordDTO
            ? null
            : ActivityRefusal::LinkUnavailable;
    }

    private function activity(string $id, ActivityDataDTO $data): Activity
    {
        return new Activity($id, CatalogueName::fromString($data->name), $data->description, $data->startsOn, $data->endsOn, $data->link);
    }

    private function save(Activity $activity, ?string $edited): Activity
    {
        $this->refuse($this->activities->nameTaken($activity->name, $edited) ? ActivityRefusal::NameTaken : null);
        $this->activities->save($activity);

        return $activity;
    }

    private function find(string $id): Activity
    {
        return $this->activities->find($id) ?? throw ActivityNotFoundException::withId($id);
    }

    private function refuse(?ActivityRefusal $refusal): void
    {
        if ($refusal instanceof ActivityRefusal) {
            throw ActivityRefusedException::because($refusal);
        }
    }
}
