<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\OpeningServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Exceptions\AccountNotFoundException;
use Modules\Treasury\Domain\Exceptions\AccountRefusedException;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

final class AccountServiceTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_accounts_are_stored_trimmed_one_after_another(): void
    {
        $cash = $this->anAccount(' Caja ', AccountType::Cash);
        $bank = $this->anAccount('Banco', iban: 'es91 2100 0418 4502 0005 1332');

        $this->assertSame(['Caja', 'Banco'], TreasuryAccountModel::query()->orderBy('sort')->pluck('name')->all());
        $this->assertDatabaseHas('treasury_accounts', ['id' => $cash->id, 'type' => 'cash', 'iban' => null, 'is_active' => true, 'sort' => 1]);
        $this->assertDatabaseHas('treasury_accounts', ['id' => $bank->id, 'type' => 'bank', 'iban' => 'ES9121000418450200051332', 'sort' => 2]);
    }

    public function test_a_cash_box_never_keeps_an_iban(): void
    {
        $bank = $this->anAccount('Banco', iban: 'ES9121000418450200051332');

        $cash = $this->accounts()->update($bank->id, new AccountDataDTO('Caja', AccountType::Cash, 'ES9121000418450200051332'));

        $this->assertNull($cash->iban);
        $this->assertDatabaseHas('treasury_accounts', ['id' => $bank->id, 'iban' => null]);
    }

    public function test_a_wrong_iban_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->anAccount('Banco', iban: 'ES0021000418450200051332');
    }

    public function test_a_name_already_taken_is_refused_whatever_its_capitals(): void
    {
        $bank = $this->anAccount('Órbita');
        $other = $this->anAccount('Caja', AccountType::Cash);

        $this->assertRefused(AccountRefusal::NameTaken, fn () => $this->anAccount(' órbita '));
        $this->assertRefused(AccountRefusal::NameTaken, fn () => $this->accounts()->update($other->id, new AccountDataDTO('ÓRBITA', AccountType::Cash)));
        // Its own name in other capitals is no other account's
        $this->assertSame('ÓRBITA', $this->accounts()->update($bank->id, new AccountDataDTO('ÓRBITA', AccountType::Bank))->name->value);
    }

    public function test_an_unused_account_is_deleted(): void
    {
        $account = $this->anAccount();

        $this->assertNull($this->accounts()->deletionRefusal($account->id));
        $this->accounts()->delete($account->id);

        $this->assertDatabaseCount('treasury_accounts', 0);
    }

    public function test_one_that_opened_with_money_is_kept_but_may_be_switched_off(): void
    {
        $bank = $this->anAccount();
        $empty = $this->anAccount('Caja', AccountType::Cash);
        $this->firstYear(opening: $this->opening([$bank->id => 5_000, $empty->id => 0]));

        $this->assertRefused(AccountRefusal::HasOpeningBalance, fn () => $this->accounts()->delete($bank->id));
        $this->assertFalse($this->accounts()->update($bank->id, new AccountDataDTO('Banco', AccountType::Bank, isActive: false))->isActive);
        // One that held nothing was never used
        $this->accounts()->delete($empty->id);
        $this->assertDatabaseCount('treasury_accounts', 1);
    }

    public function test_one_the_settings_use_is_neither_deleted_nor_switched_off(): void
    {
        $bank = $this->anAccount();
        app(TreasurySettingsInterface::class)->save(new TreasurySettings(StartMonth::of(1), ['transfer' => $bank->id], null));

        $this->assertRefused(AccountRefusal::InSettings, fn () => $this->accounts()->delete($bank->id));
        $this->assertRefused(AccountRefusal::InSettings, fn () => $this->accounts()->update($bank->id, new AccountDataDTO('Banco', AccountType::Bank, isActive: false)));
        $this->assertSame('Banco nuevo', $this->accounts()->update($bank->id, new AccountDataDTO('Banco nuevo', AccountType::Bank))->name->value);
    }

    public function test_one_that_opened_overdrawn_is_never_made_a_cash_box(): void
    {
        $bank = $this->anAccount();
        $this->firstYear(opening: $this->opening([$bank->id => -100]));

        $this->assertRefused(AccountRefusal::OpeningOverdrawn, fn () => $this->accounts()->update($bank->id, new AccountDataDTO('Banco', AccountType::Cash)));
        app(OpeningServiceInterface::class)->change($this->opening([$bank->id => 100]), null);
        $this->assertSame(AccountType::Cash, $this->accounts()->update($bank->id, new AccountDataDTO('Banco', AccountType::Cash))->type);
    }

    public function test_an_account_that_does_not_exist_is_not_found(): void
    {
        $this->expectException(AccountNotFoundException::class);

        $this->accounts()->delete('019b0000-0000-7000-8000-000000000000');
    }

    private function accounts(): AccountServiceInterface
    {
        return app(AccountServiceInterface::class);
    }

    private function assertRefused(AccountRefusal $reason, callable $change): void
    {
        try {
            $change();
            $this->fail('It should be refused');
        } catch (AccountRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }
    }
}
