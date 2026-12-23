<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\DTOs\BalanceCheckDataDTO;
use Modules\Treasury\Application\DTOs\BalanceCheckDaysDTO;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Application\Services\TreasuryBalancesInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\BalanceCheckRefusal;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckNotFoundException;
use Modules\Treasury\Domain\Exceptions\BalanceCheckRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BalanceCheckRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class BalanceCheckService implements BalanceCheckServiceInterface
{
    public function __construct(
        private BalanceCheckRepositoryInterface $checks,
        private AccountRepositoryInterface $accounts,
        private FiscalYearRepositoryInterface $years,
        private TreasuryBalancesInterface $balances,
        private TreasurySettingsInterface $settings,
        private ChangeLogInterface $changes,
        private TimezoneServiceInterface $timezones,
        private TreasuryWriteLock $lock,
    ) {}

    public function refusal(string $accountId): ?BalanceCheckRefusal
    {
        $account = $this->account($accountId);

        return match (true) {
            $this->settings->current()->unclassifiedAccountId === $account->id => BalanceCheckRefusal::NotARealAccount,
            ! $this->days() instanceof BalanceCheckDaysDTO => BalanceCheckRefusal::NoFiscalYear,
            default => null,
        };
    }

    public function days(): ?BalanceCheckDaysDTO
    {
        $first = $this->years->first();
        $last = $this->years->last();
        $today = $this->today();

        // Years follow one another with no gap
        return $first instanceof FiscalYear && $last instanceof FiscalYear && $first->startsOn <= $today
            ? new BalanceCheckDaysDTO($first->startsOn, min($last->endsOn, $today))
            : null;
    }

    public function book(string $accountId, DateTimeImmutable $day): Money
    {
        return $this->balances->accounts($day)[$accountId] ?? throw AccountNotFoundException::withId($accountId);
    }

    public function check(BalanceCheckDataDTO $data, Money $seen, ?string $actorId): BalanceCheck
    {
        return DB::transaction(function () use ($data, $seen, $actorId): BalanceCheck {
            // For itself: no entry is being written while the ledger is read
            $this->lock->acquire();
            $account = $this->account($data->accountId);
            $this->refuse($this->refusal($account->id));
            $this->refuse($data->checkedOn->format('Y-m-d') > $this->today()->format('Y-m-d') ? BalanceCheckRefusal::FutureDate : null);
            $year = $this->years->containing($data->checkedOn) ?? throw BalanceCheckRefusedException::because(BalanceCheckRefusal::NoFiscalYear);
            $this->refuse($data->real->isNegative() && ! $account->type->canBeOverdrawn() ? BalanceCheckRefusal::CashBelowZero : null);
            $book = $this->book($account->id, $data->checkedOn);
            $this->refuse($book->cents === $seen->cents ? null : BalanceCheckRefusal::LedgerChanged);

            $check = new BalanceCheck(Str::uuid7()->toString(), $account->id, $year->id, $data->checkedOn, $data->real, $book, $data->note, $actorId);
            $this->checks->add($check);

            return $check;
        });
    }

    public function deletionRefusal(string $id): ?BalanceCheckRefusal
    {
        return $this->deletionRefusalOf($this->find($id));
    }

    public function delete(string $id, ?string $actorId): void
    {
        DB::transaction(function () use ($id, $actorId): void {
            $this->lock->acquire();
            $check = $this->find($id);
            $this->refuse($this->deletionRefusalOf($check));
            $this->checks->delete($id);
            $this->changes->add(ChangeSubject::BalanceCheck, $check->accountId, ChangeAction::Deleted, $check->toldOnDeletion($this->account($check->accountId)->name->value), $actorId);
        });
    }

    private function deletionRefusalOf(BalanceCheck $check): ?BalanceCheckRefusal
    {
        return $this->years->find($check->fiscalYearId)?->isOpen() === true ? null : BalanceCheckRefusal::YearNotOpen;
    }

    private function account(string $id): Account
    {
        return $this->accounts->find($id) ?? throw AccountNotFoundException::withId($id);
    }

    private function find(string $id): BalanceCheck
    {
        return $this->checks->find($id) ?? throw BalanceCheckNotFoundException::withId($id);
    }

    /**
     * Today where people are, as the day it is written
     */
    private function today(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->timezones->today()->format('Y-m-d'));
    }

    private function refuse(?BalanceCheckRefusal $refusal): void
    {
        if ($refusal instanceof BalanceCheckRefusal) {
            throw BalanceCheckRefusedException::because($refusal);
        }
    }
}
