<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\AccountRefusedException;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\BalanceCheckRepositoryInterface;
use Modules\Treasury\Domain\Repositories\EntryRepositoryInterface;
use Modules\Treasury\Domain\Repositories\OpeningRepositoryInterface;
use Modules\Treasury\Domain\Repositories\StatementRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Iban;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;

final readonly class AccountService implements AccountServiceInterface
{
    public function __construct(
        private AccountRepositoryInterface $accounts,
        private OpeningRepositoryInterface $openings,
        private EntryRepositoryInterface $entries,
        private BalanceCheckRepositoryInterface $checks,
        private StatementRepositoryInterface $statements,
        private TreasurySettingsInterface $settings,
        private TreasuryWriteLock $lock,
    ) {}

    public function create(AccountDataDTO $data): Account
    {
        return DB::transaction(function () use ($data): Account {
            $this->lock->acquire();

            return $this->save(Str::uuid7()->toString(), $data, $this->accounts->nextSort(), null);
        });
    }

    public function update(string $id, AccountDataDTO $data, string $read): Account
    {
        return DB::transaction(function () use ($id, $data, $read): Account {
            $this->lock->acquire();
            $account = $this->find($id);
            $this->refuse(hash_equals($account->fingerprint(), $read) ? null : AccountRefusal::ChangedMeanwhile);

            return $this->save($id, $data, $account->sort, $id);
        });
    }

    public function delete(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $this->lock->acquire();
            $this->find($id);
            $this->refuse($this->deletionRefusal($id));
            $this->accounts->delete($id);
        });
    }

    public function deletionRefusal(string $id): ?AccountRefusal
    {
        return match (true) {
            $this->openings->balanceOf($id) instanceof Money => AccountRefusal::HasOpeningBalance,
            $this->entries->anyInAccount($id) => AccountRefusal::HasEntries,
            $this->checks->anyOfAccount($id) => AccountRefusal::HasBalanceChecks,
            $this->statements->anyOfAccount($id) => AccountRefusal::HasStatements,
            $this->settings->current()->uses($id) => AccountRefusal::InSettings,
            default => null,
        };
    }

    public function refusal(?string $id, AccountDataDTO $data): ?AccountRefusal
    {
        try {
            $taken = $this->accounts->nameTaken(CatalogueName::fromString($data->name), $id);
        } catch (InvalidArgumentException) {
            // Not a name at all: it is refused as such, not as taken
            $taken = false;
        }

        return match (true) {
            $taken => AccountRefusal::NameTaken,
            $id === null => null,
            ! $data->isActive && $this->settings->current()->uses($id) => AccountRefusal::InSettings,
            ! $data->type->canBeOverdrawn() && $this->openings->balanceOf($id)?->isNegative() === true => AccountRefusal::OpeningOverdrawn,
            default => null,
        };
    }

    private function save(string $id, AccountDataDTO $data, int $sort, ?string $edited): Account
    {
        $iban = $data->type === AccountType::Bank ? CatalogueName::normalise($data->iban ?? '') : '';
        $account = new Account(
            id: $id,
            name: CatalogueName::fromString($data->name),
            type: $data->type,
            iban: $iban === '' ? null : Iban::fromString($iban),
            sort: $sort,
            isActive: $data->isActive,
        );
        $this->refuse($this->refusal($edited, $data));
        $this->accounts->save($account);

        return $account;
    }

    private function find(string $id): Account
    {
        return $this->accounts->find($id) ?? throw AccountNotFoundException::withId($id);
    }

    private function refuse(?AccountRefusal $refusal): void
    {
        if ($refusal instanceof AccountRefusal) {
            throw AccountRefusedException::because($refusal);
        }
    }
}
