<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\PaymentMethod;
use Modules\Treasury\Domain\Enums\SettingsRefusal;
use Modules\Treasury\Domain\Exceptions\SettingsRefusedException;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;

final class TreasurySettingsTest extends ModuleTestCase
{
    use CreatesTreasury;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_without_anything_saved_years_start_in_january_and_no_account_is_chosen(): void
    {
        $settings = $this->settings()->current();

        $this->assertSame(1, $settings->startMonth->value);
        $this->assertSame([], $settings->accountIds());
        $this->assertTrue($this->settings()->canChangeStartMonth());
    }

    public function test_they_are_saved_where_the_core_keeps_the_settings_of_a_module(): void
    {
        $bank = $this->anAccount();
        $doubts = $this->anAccount('Pendiente de clasificar', AccountType::Cash);

        $this->saveSettings(new TreasurySettings(StartMonth::of(9), ['transfer' => $bank->id, 'card' => $bank->id], $doubts->id));

        $current = $this->settings()->current();
        $this->assertSame(9, $current->startMonth->value);
        $this->assertSame($bank->id, $current->accountFor(PaymentMethod::Card));
        $this->assertNull($current->accountFor(PaymentMethod::Cash));
        $this->assertSame($doubts->id, $current->unclassifiedAccountId);
        $this->assertSame($current->toStored(), array_intersect_key(
            app(ModuleManagerServiceInterface::class)->getSettings(new ModuleName('treasury')),
            $current->toStored(),
        ));
    }

    public function test_the_month_is_fixed_while_there_is_a_fiscal_year(): void
    {
        $bank = $this->anAccount();
        $year = $this->firstYear(opening: $this->opening([$bank->id => 0]));

        $this->assertFalse($this->settings()->canChangeStartMonth());
        $this->assertRefused(SettingsRefusal::StartMonthFixed, new TreasurySettings(StartMonth::of(9), [], null));
        // The rest may still change
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['transfer' => $bank->id], null));
        $this->assertSame($bank->id, $this->settings()->current()->accountFor(PaymentMethod::Transfer));

        app(FiscalYearServiceInterface::class)->delete($year->id, null);
        $this->saveSettings(new TreasurySettings(StartMonth::of(9), [], null));
        $this->assertSame(9, $this->settings()->current()->startMonth->value);
    }

    public function test_only_active_accounts_that_exist_are_chosen(): void
    {
        $off = $this->anAccount('Antigua', isActive: false);

        $this->assertRefused(SettingsRefusal::AccountUnavailable, new TreasurySettings(StartMonth::of(1), ['cash' => $off->id], null));
        $this->assertRefused(SettingsRefusal::AccountUnavailable, new TreasurySettings(StartMonth::of(1), [], '019b0000-0000-7000-8000-000000000000'));
    }

    public function test_pending_of_classification_is_an_account_of_its_own(): void
    {
        $bank = $this->anAccount();

        $this->assertRefused(SettingsRefusal::UnclassifiedAccountShared, new TreasurySettings(StartMonth::of(1), ['transfer' => $bank->id], $bank->id));
    }

    public function test_settings_that_read_older_ones_undo_nothing(): void
    {
        $bank = $this->anAccount();
        $read = $this->settings()->current();
        $this->saveSettings(new TreasurySettings(StartMonth::of(9), ['transfer' => $bank->id], null));

        try {
            $this->settings()->save(new TreasurySettings(StartMonth::of(1), ['card' => $bank->id], null), $read);
            $this->fail('It should be refused');
        } catch (SettingsRefusedException $refused) {
            $this->assertSame(SettingsRefusal::ChangedMeanwhile, $refused->reason);
        }

        $current = $this->settings()->current();
        $this->assertSame([9, $bank->id, null], [$current->startMonth->value, $current->accountFor(PaymentMethod::Transfer), $current->accountFor(PaymentMethod::Card)]);
    }

    private function settings(): TreasurySettingsInterface
    {
        return app(TreasurySettingsInterface::class);
    }

    private function assertRefused(SettingsRefusal $reason, TreasurySettings $settings): void
    {
        $before = $this->settings()->current();

        try {
            $this->saveSettings($settings);
            $this->fail('It should be refused');
        } catch (SettingsRefusedException $refused) {
            $this->assertSame($reason, $refused->reason);
        }

        $this->assertEquals($before, $this->settings()->current());
    }
}
