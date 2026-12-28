<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\Category;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Enums\OpeningRefusal;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Exceptions\OpeningRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\CategoryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\ChangeLogInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\Repositories\GrantRepositoryInterface;
use Modules\Treasury\Domain\Repositories\OpeningRepositoryInterface;
use Modules\Treasury\Domain\Repositories\PendingRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\EquityPosition;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Jobs\PassAllPaymentsJob;

final readonly class OpeningService implements OpeningServiceInterface
{
    public function __construct(
        private FiscalYearRepositoryInterface $years,
        private OpeningRepositoryInterface $openings,
        private AccountRepositoryInterface $accounts,
        private CategoryRepositoryInterface $categories,
        private EntryRepositoryInterface $entries,
        private PendingRepositoryInterface $pendings,
        private GrantRepositoryInterface $grants,
        private TreasurySettingsInterface $settings,
        private ChangeLogInterface $changes,
        private TimezoneServiceInterface $timezones,
        private TreasuryWriteLock $lock,
    ) {}

    public function startChoices(): array
    {
        return $this->years->any() ? [] : $this->settings->current()->startMonth->firstYearStarts($this->timezones->today());
    }

    public function yearUnderWay(): DateTimeImmutable
    {
        return $this->settings->current()->startMonth->yearUnderWay($this->timezones->today());
    }

    public function accounts(): array
    {
        return array_values(array_filter(
            $this->accounts->all(),
            fn (Account $account): bool => $account->isActive || $this->openings->balanceOf($account->id) instanceof Money,
        ));
    }

    public function current(): ?Opening
    {
        $first = $this->years->first();

        return $first instanceof FiscalYear ? $this->openings->of($first->id) : null;
    }

    public function openFirstYear(string $startsOn, Opening $opening, ?string $actorId): FiscalYear
    {
        return DB::transaction(function () use ($startsOn, $opening, $actorId): FiscalYear {
            $this->lock->acquire();

            if ($this->years->any()) {
                throw FiscalYearRefusedException::because(FiscalYearRefusal::AlreadyStarted);
            }

            $year = FiscalYear::first(Str::uuid7()->toString(), $this->offered($startsOn), $actorId);
            $this->check($opening, null);
            $this->years->add($year);
            $this->openings->replace($year->id, $opening);
            $this->changes->add(ChangeSubject::Opening, $year->id, ChangeAction::Created, [], $actorId);
            PassAllPaymentsJob::dispatch()->afterCommit();

            return $year;
        });
    }

    public function change(Opening $opening, string $read, ?string $actorId): void
    {
        DB::transaction(function () use ($opening, $read, $actorId): void {
            $this->lock->acquire();
            $year = $this->years->first() ?? throw FiscalYearRefusedException::because(FiscalYearRefusal::NotStarted);

            if (! $year->isOpen()) {
                throw FiscalYearRefusedException::because(FiscalYearRefusal::NotOpen);
            }

            $before = $this->openings->of($year->id);

            // The lock puts two corrections in order; this is what keeps the second from undoing the first
            if (! hash_equals($before->fingerprint(), $read)) {
                throw OpeningRefusedException::because(OpeningRefusal::ChangedMeanwhile);
            }

            $this->check($opening, $year->id);
            $this->openings->replace($year->id, $opening);
            $changes = $before->changesTo($this->openings->of($year->id), $this->accounts->names());

            // Saved as it was: nothing to tell
            if ($changes !== []) {
                $this->changes->add(ChangeSubject::Opening, $year->id, ChangeAction::Updated, $changes, $actorId);
            }
        });
    }

    /**
     * One of the days offered, with the month the settings hold now
     */
    private function offered(string $startsOn): DateTimeImmutable
    {
        foreach ($this->startChoices() as $day) {
            if ($day->format('Y-m-d') === $startsOn) {
                return $day;
            }
        }

        throw FiscalYearRefusedException::because(FiscalYearRefusal::StartNotOffered);
    }

    /**
     * @throws OpeningRefusedException
     */
    private function check(Opening $opening, ?string $fiscalYearId): void
    {
        $refusal = $this->balancesRefusal($opening)
            ?? ($this->changesAKindInUse($opening, $fiscalYearId) ? OpeningRefusal::KindFixed : null)
            ?? ($this->changesAPendingInUse($opening, $fiscalYearId) ? OpeningRefusal::PendingInUse : null)
            ?? ($this->changesAPendingOfAGrant($opening, $fiscalYearId) ? OpeningRefusal::PendingOfGrant : null)
            ?? ($this->saysMoreLeft($opening) ? OpeningRefusal::PendingOverLeft : null)
            ?? $this->namesRefusal($opening, $fiscalYearId);

        if ($refusal instanceof OpeningRefusal) {
            throw OpeningRefusedException::because($refusal);
        }
    }

    private function balancesRefusal(Opening $opening): ?OpeningRefusal
    {
        $missing = [];

        foreach ($this->accounts() as $account) {
            $missing[$account->id] = $account;
        }

        if ($missing === []) {
            return OpeningRefusal::NoAccounts;
        }

        foreach ($opening->balances as $balance) {
            // Taken out as it is said: an account said twice is unknown the second time
            $account = $missing[$balance->accountId] ?? null;
            unset($missing[$balance->accountId]);

            if (! $account instanceof Account) {
                return OpeningRefusal::AccountUnknown;
            }

            if ($balance->amount->isNegative() && ! $account->type->canBeOverdrawn()) {
                return OpeningRefusal::CashOverdrawn;
            }
        }

        return $missing === [] ? null : OpeningRefusal::BalanceMissing;
    }

    /**
     * Its movements in the ledger say what it is: a loan with entries never becomes a deposit
     */
    private function changesAKindInUse(Opening $opening, ?string $fiscalYearId): bool
    {
        $kinds = [];

        foreach ($fiscalYearId === null ? [] : $this->openings->of($fiscalYearId)->equity as $position) {
            $kinds[(string) $position->categoryId] = $position->kind;
        }

        foreach ($opening->equity as $position) {
            $id = (string) $position->categoryId;

            if (isset($kinds[$id]) && $kinds[$id] !== $position->kind && $this->entries->anyInCategory($id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What has been settled or given up was pending: it stays there, the way round it was, and for no
     * less than that
     */
    private function changesAPendingInUse(Opening $opening, ?string $fiscalYearId): bool
    {
        $after = [];

        foreach ($opening->pendings as $pending) {
            $after[(string) $pending->id] = $pending;
        }

        return array_any($fiscalYearId === null ? [] : $this->openings->of($fiscalYearId)->pendings, function (Pending $before) use ($after): bool {
            $id = (string) $before->id;
            $now = $after[$id] ?? null;

            return $this->pendings->isUsed($id)
                && ($now?->direction !== $before->direction || $now->amount->cents < $this->pendings->settledOf($id)->cents);
        });
    }

    /**
     * What a grant says is money of it stays there, the way round it is: taken out here, it would not come
     * in of the grant any more, or would be owed again, without a word
     */
    private function changesAPendingOfAGrant(Opening $opening, ?string $fiscalYearId): bool
    {
        $directions = [];

        foreach ($opening->pendings as $pending) {
            $directions[(string) $pending->id] = $pending->direction;
        }

        return array_any(
            $fiscalYearId === null ? [] : $this->openings->of($fiscalYearId)->pendings,
            fn (Pending $before): bool => ($directions[(string) $before->id] ?? null) !== $before->direction && $this->pendings->find((string) $before->id)?->grantId !== null,
        );
    }

    /**
     * Whether it has more to be paid of a grant than what was left of it, which would be of something else
     */
    private function saysMoreLeft(Opening $opening): bool
    {
        return array_any($this->grants->withBefore(), static function (Grant $grant) use ($opening): bool {
            $sum = static fn (PendingDirection $direction): Money => Money::sum(array_values(array_map(
                static fn (Pending $pending): Money => $pending->amount,
                array_filter($opening->pendings, static fn (Pending $pending): bool => $pending->direction === $direction && in_array($pending->id, $grant->before->pendingIds, true)),
            )));
            $toPay = $sum(PendingDirection::Payable);

            return $toPay->isPositive() && $toPay->cents > $grant->before->left($sum(PendingDirection::Receivable))->cents;
        });
    }

    /**
     * Two things never share a name. A new one takes over the category of its own kind that the
     * catalogue has with it, while that is active; any other category keeps its name.
     */
    private function namesRefusal(Opening $opening, ?string $fiscalYearId): ?OpeningRefusal
    {
        $ids = static fn (Opening $opening): array => array_filter(array_map(static fn (EquityPosition $position): ?string => $position->categoryId, $opening->equity));
        // Those this opening already had and still has: their names are the ones it says now
        $kept = $fiscalYearId === null ? [] : array_intersect($ids($this->openings->of($fiscalYearId)), $ids($opening));
        $seen = [];

        foreach ($opening->equity as $position) {
            $key = $position->name->comparisonKey();
            $other = $this->categories->named($position->name);

            if (isset($seen[$key])) {
                return OpeningRefusal::NameTaken;
            }

            $seen[$key] = true;

            if (! $other instanceof Category || in_array($other->id, $kept, true)) {
                continue;
            }

            if ($other->equityKind !== $position->kind || in_array($position->categoryId, $kept, true)) {
                return OpeningRefusal::NameTaken;
            }

            if (! $other->isActive) {
                return OpeningRefusal::CategoryInactive;
            }
        }

        return null;
    }
}
