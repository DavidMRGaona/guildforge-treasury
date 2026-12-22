<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\EquityPosition;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;
use Modules\Treasury\Domain\ValueObjects\OpeningBalance;
use Modules\Treasury\Domain\ValueObjects\Pending;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;

/**
 * Accounts and fiscal years for the tests, through the module's own services
 */
trait CreatesTreasury
{
    protected function anAccount(string $name = 'Banco', AccountType $type = AccountType::Bank, bool $isActive = true, ?string $iban = null): Account
    {
        return app(AccountServiceInterface::class)->create(new AccountDataDTO($name, $type, $iban, $isActive));
    }

    /**
     * Edits an account having read it as it is now
     */
    protected function editAccount(string $id, AccountDataDTO $data): Account
    {
        return app(AccountServiceInterface::class)->update($id, $data, app(AccountRepositoryInterface::class)->find($id)?->fingerprint() ?? '');
    }

    /**
     * @param  array<string, int>  $balances  account id => cents
     * @param  list<EquityPosition>  $equity
     * @param  list<Pending>  $pendings
     */
    protected function opening(array $balances, array $equity = [], array $pendings = []): Opening
    {
        $of = [];

        foreach ($balances as $accountId => $cents) {
            $of[] = new OpeningBalance($accountId, Money::fromCents($cents));
        }

        return new Opening($of, $equity, $pendings);
    }

    protected function equity(EquityKind $kind, string $name, int $cents, ?string $categoryId = null): EquityPosition
    {
        return new EquityPosition($categoryId, $kind, CatalogueName::fromString($name), Money::fromCents($cents));
    }

    protected function pending(PendingDirection $direction, string $concept, int $cents, ?string $id = null): Pending
    {
        return new Pending($id, $direction, $concept, Money::fromCents($cents));
    }

    /**
     * The first fiscal year, with one account holding 100 € unless told otherwise
     */
    protected function firstYear(string $startsOn = '2026-01-01', ?Opening $opening = null): FiscalYear
    {
        return app(OpeningServiceInterface::class)->openFirstYear(
            $startsOn,
            $opening ?? $this->opening([$this->anAccount()->id => 10_000]),
            null,
        );
    }

    /**
     * Corrects the opening having read the one there is now
     */
    protected function correct(Opening $opening): void
    {
        $service = app(OpeningServiceInterface::class);
        $service->change($opening, $service->current()?->fingerprint() ?? '', null);
    }

    /**
     * Saves the settings having read those there are now
     */
    protected function saveSettings(TreasurySettings $settings): void
    {
        $service = app(TreasurySettingsInterface::class);
        $service->save($settings, $service->current());
    }

    protected function closed(FiscalYear $year): FiscalYear
    {
        return app(FiscalYearServiceInterface::class)->close($year->id);
    }

    protected function approved(FiscalYear $year): FiscalYear
    {
        $this->closed($year);

        return app(FiscalYearServiceInterface::class)->approve($year->id);
    }
}
