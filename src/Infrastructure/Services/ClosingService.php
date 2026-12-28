<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\PreviousAccountsDTO;
use Modules\Treasury\Application\DTOs\YearAccountsDTO;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearStatus;
use Modules\Treasury\Domain\Enums\PreviousYearStanding;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Repositories\AnnualAccountsRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\FieldChange;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Jobs\PassAllPaymentsJob;

final readonly class ClosingService implements ClosingServiceInterface
{
    public function __construct(
        private FiscalYearRepositoryInterface $years,
        private AnnualAccountsRepositoryInterface $accounts,
        private AnnualAccountsCalculator $calculator,
        private ChangeLogInterface $changes,
        private TimezoneServiceInterface $timezones,
        private TreasuryWriteLock $lock,
    ) {}

    public function show(string $fiscalYearId): YearAccountsDTO
    {
        return $this->accountsOf($this->find($fiscalYearId));
    }

    public function previous(string $fiscalYearId): ?PreviousAccountsDTO
    {
        $year = $this->find($fiscalYearId);
        $previous = $year->isFirst() ? null : $this->years->containing($year->startsOn->modify('-1 day'));

        if (! $previous instanceof FiscalYear) {
            return null;
        }

        if ($previous->isOpen() || $previous->isOutdated) {
            return new PreviousAccountsDTO($previous->label, $previous->isOpen() ? PreviousYearStanding::Open : PreviousYearStanding::Outdated);
        }

        try {
            return new PreviousAccountsDTO(
                $previous->label,
                $previous->status === FiscalYearStatus::Approved ? PreviousYearStanding::Approved : PreviousYearStanding::Waiting,
                $this->accounts->of($previous->id),
            );
        } catch (AnnualAccountsUnavailableException) {
            return new PreviousAccountsDTO($previous->label, PreviousYearStanding::Unreadable);
        }
    }

    public function closingRefusal(string $fiscalYearId): ?FiscalYearRefusal
    {
        $year = $this->find($fiscalYearId);

        return match (true) {
            $year->status === FiscalYearStatus::Approved => FiscalYearRefusal::Approved,
            ! $year->isOpen() => FiscalYearRefusal::NotOpen,
            // Calendar days compared as written: today is the display zone's
            $year->endsOn->format('Y-m-d') >= $this->today() => FiscalYearRefusal::NotOver,
            // One waiting for the assembly at a time follows from the order: every earlier one is approved
            $this->years->anyEarlierNotApproved($year->position) => FiscalYearRefusal::EarlierNotApproved,
            default => null,
        };
    }

    public function close(string $fiscalYearId, string $read, ?string $actorId): FiscalYear
    {
        return DB::transaction(function () use ($fiscalYearId, $read, $actorId): FiscalYear {
            $this->lock->acquire();
            $this->refuse($this->closingRefusal($fiscalYearId));
            $year = $this->find($fiscalYearId);
            $accounts = $this->readAs($read, $year)->accounts;

            // Both sides are worked out apart: a difference is a mistake of the treasury itself, never
            // of whoever closes, and nothing is approved with it
            if ($accounts->balance->gap()->cents !== 0) {
                Log::error('The accounts of a treasury fiscal year do not balance', ['fiscal_year_id' => $year->id, 'gap_cents' => $accounts->balance->gap()->cents]);
                $this->refuse(FiscalYearRefusal::DoesNotBalance);
            }

            $year->close();
            $this->years->saveStatus($year);
            $this->accounts->close($year->id, $accounts, $actorId);
            $this->tell($year, ChangeAction::Closed, $this->figures($accounts, isClosing: true), $actorId);

            return $year;
        });
    }

    public function reopen(string $fiscalYearId, ?string $actorId): FiscalYear
    {
        return DB::transaction(function () use ($fiscalYearId, $actorId): FiscalYear {
            $this->lock->acquire();
            $year = $this->find($fiscalYearId);
            $year->reopen();
            $figures = $this->figuresBefore($year);
            $this->years->saveStatus($year);
            $this->accounts->reopen($year->id);
            $this->tell($year, ChangeAction::Reopened, $figures, $actorId);
            // What changed in an approved year may have been waiting for one that takes it
            PassAllPaymentsJob::dispatch()->afterCommit();

            return $year;
        });
    }

    public function approve(string $fiscalYearId, DateTimeImmutable $assemblyOn, string $minutes, string $read, ?string $actorId): FiscalYear
    {
        $minutes = CatalogueName::normalise($minutes);

        if ($minutes === '' || mb_strlen($minutes) > Budget::MINUTES_MAX_LENGTH) {
            throw new InvalidArgumentException('What a general assembly approves says in which minutes');
        }

        return DB::transaction(function () use ($fiscalYearId, $assemblyOn, $minutes, $read, $actorId): FiscalYear {
            $this->lock->acquire();
            $year = $this->find($fiscalYearId);
            $year->approve();
            $this->readAs($read, $year);
            $day = $assemblyOn->format('Y-m-d');
            $this->refuse(match (true) {
                $day <= $year->endsOn->format('Y-m-d') => FiscalYearRefusal::AssemblyBeforeEnd,
                $day > $this->today() => FiscalYearRefusal::AssemblyInFuture,
                default => null,
            });
            $this->years->saveStatus($year);
            $this->accounts->approve($year->id, $assemblyOn, $minutes, $actorId);
            $this->tell($year, ChangeAction::Approved, [new FieldChange('assembly_on', null, $day), new FieldChange('minutes', null, $minutes)], $actorId);

            return $year;
        });
    }

    public function saveReport(string $fiscalYearId, AnnualReport $report, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($fiscalYearId, $report, $read, $actorId): void {
            $this->lock->acquire();
            $year = $this->find($fiscalYearId);
            $this->refuse($year->status === FiscalYearStatus::Approved ? FiscalYearRefusal::Approved : null);
            $before = $this->accounts->reportOf($fiscalYearId);
            $this->refuse($before->fingerprint() === $read ? null : FiscalYearRefusal::ChangedMeanwhile);
            $changes = $before->changesTo($report);

            if ($changes !== []) {
                $this->accounts->saveReport($fiscalYearId, $report);
                $this->tell($year, ChangeAction::ReportWritten, $changes, $actorId);
            }
        });
    }

    /**
     * What it was closed with, never worked out again; what it would be closed with while it is open
     */
    private function accountsOf(FiscalYear $year): YearAccountsDTO
    {
        return new YearAccountsDTO(
            $year,
            $year->isOpen() ? $this->calculator->of($year) : $this->accounts->of($year->id),
            $this->accounts->reportOf($year->id),
        );
    }

    /**
     * @throws FiscalYearRefusedException when they are not the ones that were read
     */
    private function readAs(string $read, FiscalYear $year): YearAccountsDTO
    {
        $accounts = $this->accountsOf($year);
        $this->refuse($accounts->fingerprint() === $read ? null : FiscalYearRefusal::ChangedMeanwhile);

        return $accounts;
    }

    /**
     * What it says in its history that is thrown away. Reopening it is how a copy nobody can read is
     * put right, so it never needs to be read.
     *
     * @return list<FieldChange>
     */
    private function figuresBefore(FiscalYear $year): array
    {
        try {
            return $this->figures($this->accounts->of($year->id), isClosing: false);
        } catch (AnnualAccountsUnavailableException) {
            return [];
        }
    }

    /**
     * @return list<FieldChange>
     */
    private function figures(AnnualAccounts $accounts, bool $isClosing): array
    {
        return array_map(
            static fn (string $field, int $cents): FieldChange => $isClosing ? new FieldChange($field, null, (string) $cents) : new FieldChange($field, (string) $cents, null),
            ['surplus', 'net_worth'],
            [$accounts->balance->surplus->cents, $accounts->balance->netWorth()->cents],
        );
    }

    /**
     * @param  list<FieldChange>  $changes
     */
    private function tell(FiscalYear $year, ChangeAction $action, array $changes, ?string $actorId): void
    {
        $this->changes->add(ChangeSubject::FiscalYear, $year->id, $action, $changes, $actorId);
    }

    private function today(): string
    {
        return $this->timezones->today()->format('Y-m-d');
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
