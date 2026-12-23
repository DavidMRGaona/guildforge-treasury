<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\StartedDraftDTO;
use Modules\Treasury\Application\Services\BudgetServiceInterface;
use Modules\Treasury\Domain\Entities\Activity;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\BudgetRefusal;
use Modules\Treasury\Domain\Enums\BudgetSource;
use Modules\Treasury\Domain\Enums\CategoryType;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\BudgetRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetLine;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class BudgetService implements BudgetServiceInterface
{
    public function __construct(
        private BudgetRepositoryInterface $budgets,
        private FiscalYearRepositoryInterface $years,
        private ActivityRepositoryInterface $activities,
        private CategoryRepositoryInterface $categories,
        private ChangeLogInterface $changes,
        private TimezoneServiceInterface $timezones,
        private TreasuryWriteLock $lock,
    ) {}

    public function sources(BudgetOwner $owner): array
    {
        if ($this->refusal($owner) instanceof BudgetRefusal || $this->budgets->draftOf($owner) instanceof Budget) {
            return [];
        }

        return array_values(array_filter(
            BudgetSource::cases(),
            fn (BudgetSource $source): bool => $source === BudgetSource::Blank || $this->toCopy($owner, $source) instanceof Budget,
        ));
    }

    public function startDraft(BudgetOwner $owner, BudgetSource $source, ?string $actorId): StartedDraftDTO
    {
        return DB::transaction(function () use ($owner, $source, $actorId): StartedDraftDTO {
            $this->lock->acquire();
            $this->refuse($this->refusal($owner));
            $this->refuse($this->budgets->draftOf($owner) instanceof Budget ? BudgetRefusal::DraftExists : null);
            $from = $this->toCopy($owner, $source);
            $this->refuse($source !== BudgetSource::Blank && ! $from instanceof Budget ? BudgetRefusal::NothingToCopy : null);
            [$lines, $leftOut] = $this->copied($from, $source);
            $draft = new Budget(Str::uuid7()->toString(), $owner, ($this->budgets->currentOf($owner)->version ?? 0) + 1, lines: $lines);
            $this->budgets->save($draft);
            $this->tell($draft, ChangeAction::Created, [$this->versionOf(null, $draft), ...$draft->withLines([])->changesTo($draft, $this->categories->names())], $actorId);

            return new StartedDraftDTO($draft, $leftOut);
        });
    }

    public function saveDraft(BudgetOwner $owner, array $amounts, string $read, ?string $actorId): Budget
    {
        return DB::transaction(function () use ($owner, $amounts, $read, $actorId): Budget {
            $this->lock->acquire();
            $this->refuse($this->refusal($owner));
            $before = $this->draftAsRead($owner, $read);
            $lines = [];

            foreach ($amounts as $categoryId => $amount) {
                $this->refuse($this->categoryRefusal($categoryId, $before));
                $lines[] = new BudgetLine($categoryId, $amount);
            }

            $after = $before->withLines($lines);
            $changes = $before->changesTo($after, $this->categories->names());

            // Saved as it was: nothing to tell
            if ($changes !== []) {
                $this->budgets->save($after);
                $this->tell($after, ChangeAction::Updated, $changes, $actorId);
            }

            return $after;
        });
    }

    public function deleteDraft(BudgetOwner $owner, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($owner, $read, $actorId): void {
            $this->lock->acquire();
            $draft = $this->draftAsRead($owner, $read);
            $this->budgets->delete($draft->id);
            $this->tell($draft, ChangeAction::Deleted, [$this->versionOf($draft, null), ...$draft->changesTo(null, $this->categories->names())], $actorId);
        });
    }

    public function approve(string $fiscalYearId, DateTimeImmutable $assemblyOn, string $minutes, string $read, ?string $actorId): Budget
    {
        return DB::transaction(function () use ($fiscalYearId, $assemblyOn, $minutes, $read, $actorId): Budget {
            $this->lock->acquire();
            $owner = BudgetOwner::fiscalYear($fiscalYearId);
            $draft = $this->draftToDecide($owner, $read);
            // Calendar days compared as written: today is the display zone's
            $this->refuse($assemblyOn->format('Y-m-d') > $this->timezones->today()->format('Y-m-d') ? BudgetRefusal::AssemblyInFuture : null);
            $previous = $this->budgets->currentOf($owner)?->assemblyOn;
            $this->refuse($previous instanceof DateTimeImmutable && $assemblyOn->format('Y-m-d') < $previous->format('Y-m-d') ? BudgetRefusal::AssemblyBeforePrevious : null);
            $approved = $draft->approved($assemblyOn, $minutes, $this->categories->names());
            $this->budgets->save($approved, $actorId);
            $this->tell($approved, ChangeAction::Approved, [
                $this->versionOf(null, $approved),
                new FieldChange('assembly_on', null, $assemblyOn->format('Y-m-d')),
                new FieldChange('minutes', null, $approved->minutes),
            ], $actorId);

            return $approved;
        });
    }

    public function fix(string $activityId, string $read, ?string $actorId): Budget
    {
        return DB::transaction(function () use ($activityId, $read, $actorId): Budget {
            $this->lock->acquire();
            $fixed = $this->draftToDecide(BudgetOwner::activity($activityId), $read)->fixed($this->categories->names());
            $this->budgets->save($fixed, $actorId);
            $this->tell($fixed, ChangeAction::Fixed, [$this->versionOf(null, $fixed)], $actorId);

            return $fixed;
        });
    }

    public function fingerprint(Budget $budget): string
    {
        return $budget->fingerprint($this->categories->names());
    }

    public function refusal(BudgetOwner $owner): ?BudgetRefusal
    {
        if ($owner->fiscalYearId !== null) {
            return match ($this->year($owner->fiscalYearId)->status) {
                FiscalYearStatus::Open => null,
                FiscalYearStatus::Closed => BudgetRefusal::YearClosed,
                FiscalYearStatus::Approved => BudgetRefusal::YearApproved,
            };
        }

        $activity = $this->activities->find($owner->id());

        return match (true) {
            ! $activity instanceof Activity => throw ActivityNotFoundException::withId($owner->id()),
            $activity->isArchived => BudgetRefusal::ActivityArchived,
            default => null,
        };
    }

    private function toCopy(BudgetOwner $owner, BudgetSource $source): ?Budget
    {
        if ($source === BudgetSource::Current) {
            return $this->budgets->currentOf($owner);
        }

        // Years follow one another with no gap
        $previous = $source === BudgetSource::PreviousYear && $owner->fiscalYearId !== null
            ? $this->years->containing($this->year($owner->fiscalYearId)->startsOn->modify('-1 day'))
            : null;

        return $previous instanceof FiscalYear ? $this->budgets->currentOf(BudgetOwner::fiscalYear($previous->id)) : null;
    }

    /**
     * Its lines for a draft. A category switched off since goes on in another version of the same
     * budget, since it may have entries, and is not carried to another year.
     *
     * @return array{list<BudgetLine>, list<string>} with the names of those left out
     */
    private function copied(?Budget $from, BudgetSource $source): array
    {
        [$lines, $leftOut] = [[], []];

        foreach ($from->lines ?? [] as $line) {
            if ($source === BudgetSource::PreviousYear && $this->categories->find($line->categoryId)?->isActive !== true) {
                $leftOut[] = (string) $line->categoryName;
            } else {
                $lines[] = new BudgetLine($line->categoryId, $line->amount);
            }
        }

        return [$lines, $leftOut];
    }

    private function categoryRefusal(string $categoryId, Budget $before): ?BudgetRefusal
    {
        $category = $this->categories->find($categoryId);

        return $category instanceof Category && $category->type !== CategoryType::Equity && ($category->isActive || isset($before->lines[$categoryId]))
            ? null
            : BudgetRefusal::CategoryUnavailable;
    }

    private function draftToDecide(BudgetOwner $owner, string $read): Budget
    {
        $this->refuse($this->refusal($owner));
        $draft = $this->draftAsRead($owner, $read);
        $this->refuse($draft->lines === [] ? BudgetRefusal::IsEmpty : null);

        return $draft;
    }

    private function draftAsRead(BudgetOwner $owner, string $read): Budget
    {
        $draft = $this->draft($owner);
        $this->refuse(hash_equals($this->fingerprint($draft), $read) ? null : BudgetRefusal::ChangedMeanwhile);

        return $draft;
    }

    private function draft(BudgetOwner $owner): Budget
    {
        return $this->budgets->draftOf($owner) ?? throw BudgetRefusedException::because(BudgetRefusal::NoDraft);
    }

    private function year(string $id): FiscalYear
    {
        return $this->years->find($id) ?? throw FiscalYearNotFoundException::withId($id);
    }

    private function versionOf(?Budget $before, ?Budget $after): FieldChange
    {
        return new FieldChange('budget_version', $before instanceof Budget ? (string) $before->version : null, $after instanceof Budget ? (string) $after->version : null);
    }

    /**
     * Under what it is of, so what is told of a deleted draft is found with the rest
     *
     * @param  list<FieldChange>  $changes
     */
    private function tell(Budget $budget, ChangeAction $action, array $changes, ?string $actorId): void
    {
        $this->changes->add(ChangeSubject::Budget, $budget->owner->id(), $action, $changes, $actorId);
    }

    private function refuse(?BudgetRefusal $refusal): void
    {
        if ($refusal instanceof BudgetRefusal) {
            throw BudgetRefusedException::because($refusal);
        }
    }
}
