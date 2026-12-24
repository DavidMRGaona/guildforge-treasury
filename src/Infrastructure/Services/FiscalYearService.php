<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BalanceCheckRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BudgetRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\OpeningRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Jobs\PassAllPaymentsJob;

final readonly class FiscalYearService implements FiscalYearServiceInterface
{
    public function __construct(
        private FiscalYearRepositoryInterface $years,
        private OpeningRepositoryInterface $openings,
        private EntryRepositoryInterface $entries,
        private BalanceCheckRepositoryInterface $checks,
        private BudgetRepositoryInterface $budgets,
        private PendingRepositoryInterface $pendings,
        private AccountRepositoryInterface $accounts,
        private ChangeLogInterface $changes,
        private TimezoneServiceInterface $timezones,
        private PaymentFollowerInterface $follower,
        private TreasuryWriteLock $lock,
    ) {}

    public function hasYears(): bool
    {
        return $this->years->any();
    }

    public function nextRefusal(): ?FiscalYearRefusal
    {
        return $this->refusalAfter($this->years->last());
    }

    public function next(): ?FiscalYear
    {
        $last = $this->years->last();

        return $this->refusalAfter($last) instanceof FiscalYearRefusal ? null : $last?->next(Str::uuid7()->toString(), null);
    }

    public function openNext(?string $actorId): FiscalYear
    {
        return DB::transaction(function () use ($actorId): FiscalYear {
            $this->lock->acquire();
            $last = $this->years->last() ?? throw FiscalYearRefusedException::because(FiscalYearRefusal::NotStarted);
            $this->refuse($this->refusalAfter($last));
            $year = $last->next(Str::uuid7()->toString(), $actorId);
            $this->years->add($year);
            // Those waiting for it
            PassAllPaymentsJob::dispatch()->afterCommit();

            return $year;
        });
    }

    public function close(string $id): FiscalYear
    {
        return $this->change($id, function (FiscalYear $year): void {
            // One waiting for the assembly at a time follows from the order: every earlier one is approved
            if ($this->years->anyEarlierNotApproved($year->position)) {
                throw FiscalYearRefusedException::because(FiscalYearRefusal::EarlierNotApproved);
            }

            $year->close();
        });
    }

    public function reopen(string $id): FiscalYear
    {
        return DB::transaction(function () use ($id): FiscalYear {
            $year = $this->change($id, static function (FiscalYear $year): void {
                $year->reopen();
            });
            // What changed in an approved year may have been waiting for one that takes it
            PassAllPaymentsJob::dispatch()->afterCommit();

            return $year;
        });
    }

    public function approve(string $id): FiscalYear
    {
        return $this->change($id, static function (FiscalYear $year): void {
            $year->approve();
        });
    }

    public function deletionRefusal(string $id): ?FiscalYearRefusal
    {
        $year = $this->find($id);

        return match (true) {
            $year->status === FiscalYearStatus::Approved => FiscalYearRefusal::Approved,
            ! $year->isOpen() => FiscalYearRefusal::NotOpen,
            $this->years->last()?->id !== $year->id => FiscalYearRefusal::NotLast,
            $this->entries->anyWrittenIn($id) => FiscalYearRefusal::HasEntries,
            $this->checks->anyInYear($id) => FiscalYearRefusal::HasBalanceChecks,
            $this->budgets->anyOf(BudgetOwner::fiscalYear($id)) => FiscalYearRefusal::HasBudget,
            $this->pendings->anyInYear($id) => FiscalYearRefusal::HasPendings,
            default => null,
        };
    }

    public function delete(string $id, ?string $actorId): void
    {
        DB::transaction(function () use ($id, $actorId): void {
            $this->lock->acquire();
            $this->refuse($this->deletionRefusal($id));
            $this->follower->takeOutOf($id, $actorId);
            $this->forgetOpening($id, $actorId);
            $this->years->delete($id);

            // Only once it is really gone
            DB::afterCommit(static function () use ($id, $actorId): void {
                Log::info('Treasury fiscal year deleted', ['actor_id' => $actorId, 'fiscal_year_id' => $id]);
            });
        });
    }

    /**
     * What it opened with goes with it, and its history keeps what it said
     */
    private function forgetOpening(string $id, ?string $actorId): void
    {
        $opening = $this->openings->of($id);
        $this->openings->forget($id);

        if ($this->years->first()?->id === $id) {
            $this->changes->add(ChangeSubject::Opening, $id, ChangeAction::Deleted, $opening->changesTo(new Opening([], [], []), $this->accounts->names()), $actorId);
        }
    }

    /**
     * @param  Closure(FiscalYear): void  $change
     */
    private function change(string $id, Closure $change): FiscalYear
    {
        return DB::transaction(function () use ($id, $change): FiscalYear {
            $this->lock->acquire();
            $year = $this->find($id);
            $change($year);
            $this->years->saveStatus($year);

            return $year;
        });
    }

    private function refusalAfter(?FiscalYear $last): ?FiscalYearRefusal
    {
        return match (true) {
            ! $last instanceof FiscalYear => FiscalYearRefusal::NotStarted,
            // Calendar days compared as written: today is the display zone's
            $last->startsOn->format('Y-m-d') > $this->timezones->today()->format('Y-m-d') => FiscalYearRefusal::LastNotUnderWay,
            default => null,
        };
    }

    private function find(string $id): FiscalYear
    {
        return $this->years->find($id) ?? throw FiscalYearNotFoundException::withId($id);
    }

    private function refuse(?FiscalYearRefusal $refusal): void
    {
        if ($refusal instanceof FiscalYearRefusal) {
            throw FiscalYearRefusedException::because($refusal);
        }
    }
}
