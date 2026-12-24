<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\PendingDataDTO;
use Modules\Treasury\Application\DTOs\WriteOffDataDTO;
use Modules\Treasury\Application\Services\PendingServiceInterface;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\PendingItem;
use Modules\Treasury\Domain\Entities\WriteOff;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\ModelLine;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\PendingOrigin;
use Modules\Treasury\Domain\Enums\PendingRefusal;
use Modules\Treasury\Domain\Enums\ReservedCategory;
use Modules\Treasury\Domain\Exceptions\PendingNotFoundException;
use Modules\Treasury\Domain\Exceptions\PendingRefusedException;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

/**
 * Takes the lock of the treasury for itself: no entry settles something while it changes
 */
final readonly class PendingService implements PendingServiceInterface
{
    public function __construct(
        private PendingRepositoryInterface $pendings,
        private FiscalYearRepositoryInterface $years,
        private CategoryRepositoryInterface $categories,
        private ActivityRepositoryInterface $activities,
        private GrantRepositoryInterface $grants,
        private ChangeLogInterface $changes,
        private TreasuryWriteLock $lock,
    ) {}

    public function create(string $fiscalYearId, PendingDataDTO $data, ?string $actorId): PendingItem
    {
        return DB::transaction(function () use ($fiscalYearId, $data, $actorId): PendingItem {
            $this->lock->acquire();
            $this->refuse($this->yearRefusal($fiscalYearId));
            $pending = $this->item(Str::uuid7()->toString(), $fiscalYearId, $data);
            $this->refuse($this->placesRefusal($pending, null));
            $this->pendings->save($pending);
            $this->tell($pending->id, ChangeAction::Created, [], $actorId);

            return $pending;
        });
    }

    public function update(string $id, PendingDataDTO $data, string $read, ?string $actorId): PendingItem
    {
        return DB::transaction(function () use ($id, $data, $read, $actorId): PendingItem {
            $this->lock->acquire();
            $before = $this->asRead($id, $read);
            $after = $this->item($id, $before->fiscalYearId, $data);
            $this->refuse($this->usesRefusal($before, $after) ?? $this->placesRefusal($after, $before));
            $changes = $before->changesTo($after, $this->names());

            // Saved as it was: nothing to tell
            if ($changes !== []) {
                $this->pendings->save($after);
                $this->tell($id, ChangeAction::Updated, $changes, $actorId);
            }

            return $after;
        });
    }

    public function delete(string $id, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($id, $read, $actorId): void {
            $this->lock->acquire();
            $pending = $this->asRead($id, $read);
            $this->refuse($this->pendings->isUsed($id) ? PendingRefusal::InUse : null);
            $this->pendings->delete($id);
            $this->tell($id, ChangeAction::Deleted, $pending->changesTo(null, $this->names()), $actorId);
        });
    }

    public function writeOffYears(string $id): array
    {
        $own = $this->positionOf($this->find($id));

        return array_values(array_filter($this->years->open(), static fn (FiscalYear $year): bool => $year->position > $own));
    }

    public function writeOff(string $id, WriteOffDataDTO $data, Money $left, ?string $actorId): WriteOff
    {
        return DB::transaction(function () use ($id, $data, $left, $actorId): WriteOff {
            $this->lock->acquire();
            $pending = $this->find($id);
            $now = $pending->amount->minus($this->pendings->settledOf($id));
            $this->refuse($now->cents === $left->cents ? null : PendingRefusal::ChangedMeanwhile);
            $this->refuse($now->isPositive() ? null : PendingRefusal::NothingLeft);
            $this->refuse(array_any($this->writeOffYears($id), static fn (FiscalYear $year): bool => $year->id === $data->fiscalYearId) ? null : PendingRefusal::WriteOffYear);
            $this->refuse($this->categoryRefusal($data->categoryId, $pending->direction->writtenOffTo(), null));
            $writeOff = new WriteOff(Str::uuid7()->toString(), $id, $data->fiscalYearId, $data->categoryId, $now, $data->reason, $actorId);
            $this->pendings->addWriteOff($writeOff);
            $this->tell($id, ChangeAction::WrittenOff, $this->toldOf($writeOff, isUndone: false), $actorId);

            return $writeOff;
        });
    }

    public function undoWriteOff(string $writeOffId, ?string $actorId): void
    {
        DB::transaction(function () use ($writeOffId, $actorId): void {
            $this->lock->acquire();
            $writeOff = $this->pendings->writeOff($writeOffId) ?? throw PendingNotFoundException::withId($writeOffId);
            $this->refuse($this->yearRefusal($writeOff->fiscalYearId));
            $this->pendings->deleteWriteOff($writeOffId);
            $this->tell($writeOff->pendingId, ChangeAction::WriteOffUndone, $this->toldOf($writeOff, isUndone: true), $actorId);
        });
    }

    /**
     * What has been done with it holds: it does not turn the other way round, nor becomes less than
     * what was settled of it
     */
    private function usesRefusal(PendingItem $before, PendingItem $after): ?PendingRefusal
    {
        return match (true) {
            $after->direction !== $before->direction && $this->pendings->isUsed($before->id) => PendingRefusal::InUse,
            $after->amount->cents < $this->pendings->settledOf($before->id)->cents => PendingRefusal::SettledMore,
            default => null,
        };
    }

    /**
     * Whether its category, its activity and its grant can be used; those it already had, switched
     * off, archived or justified or not
     */
    private function placesRefusal(PendingItem $pending, ?PendingItem $before): ?PendingRefusal
    {
        $refusal = $this->categoryRefusal((string) $pending->categoryId, $pending->direction->categoryType(), $before?->categoryId);

        if ($refusal instanceof PendingRefusal) {
            return $refusal;
        }

        if ($pending->activityId !== null && $pending->activityId !== $before?->activityId) {
            $activity = $this->activities->find($pending->activityId);

            if (! $activity instanceof Activity || $activity->isArchived) {
                return PendingRefusal::ActivityUnavailable;
            }
        }

        return $pending->grantId !== null && $pending->grantId !== $before?->grantId && $this->grants->find($pending->grantId)?->status->takes(GrantShareKind::Spent) !== true
            ? PendingRefusal::GrantUnavailable
            : null;
    }

    private function categoryRefusal(string $id, CategoryType $type, ?string $had): ?PendingRefusal
    {
        $category = $this->categories->find($id);

        return match (true) {
            ! $category instanceof Category, $category->type !== $type, ! $category->isActive && $id !== $had => PendingRefusal::CategoryUnavailable,
            $category->reserved === ReservedCategory::Grants => PendingRefusal::GrantsCategory,
            $category->line === ModelLine::RepaidGrants => PendingRefusal::RepaidGrantsCategory,
            default => null,
        };
    }

    private function item(string $id, string $fiscalYearId, PendingDataDTO $data): PendingItem
    {
        return new PendingItem(
            new Pending($id, $data->direction, $data->concept, $data->amount),
            $fiscalYearId,
            PendingOrigin::Closing,
            $data->categoryId,
            $data->activityId,
            $data->direction === PendingDirection::Payable ? $data->grantId : null,
        );
    }

    /**
     * One of a closing whose year still takes changes, as somebody read it
     */
    private function asRead(string $id, string $read): PendingItem
    {
        $pending = $this->find($id);
        $this->refuse($pending->origin === PendingOrigin::Opening ? PendingRefusal::OfOpening : null);
        $this->refuse($this->yearRefusal($pending->fiscalYearId));
        $this->refuse(hash_equals($pending->fingerprint(), $read) ? null : PendingRefusal::ChangedMeanwhile);

        return $pending;
    }

    /**
     * The place among the years of the one it was left by; before the first for one of the opening
     */
    private function positionOf(PendingItem $pending): int
    {
        return $pending->origin === PendingOrigin::Opening ? 0 : $this->years->find($pending->fiscalYearId)->position ?? 0;
    }

    private function yearRefusal(string $fiscalYearId): ?PendingRefusal
    {
        return $this->years->find($fiscalYearId)?->isOpen() === true ? null : PendingRefusal::YearNotOpen;
    }

    private function find(string $id): PendingItem
    {
        return $this->pendings->find($id) ?? throw PendingNotFoundException::withId($id);
    }

    /**
     * @return list<FieldChange>
     */
    private function toldOf(WriteOff $writeOff, bool $isUndone): array
    {
        $said = [
            'fiscal_year' => $this->years->find($writeOff->fiscalYearId)?->label,
            'category' => $this->categories->names()[$writeOff->categoryId] ?? null,
            'amount' => (string) $writeOff->amount->cents,
            'reason' => $writeOff->reason,
        ];

        return array_map(
            static fn (string $field, ?string $value): FieldChange => $isUndone ? new FieldChange($field, $value, null) : new FieldChange($field, null, $value),
            array_keys($said),
            array_values($said),
        );
    }

    /**
     * @return array<string, string>
     */
    private function names(): array
    {
        return [...$this->categories->names(), ...$this->activities->names(), ...$this->grants->names()];
    }

    /**
     * @param  list<FieldChange>  $changes
     */
    private function tell(string $id, ChangeAction $action, array $changes, ?string $actorId): void
    {
        $this->changes->add(ChangeSubject::Pending, $id, $action, $changes, $actorId);
    }

    private function refuse(?PendingRefusal $refusal): void
    {
        if ($refusal instanceof PendingRefusal) {
            throw PendingRefusedException::because($refusal);
        }
    }
}
