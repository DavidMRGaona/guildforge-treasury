<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Filament\Clusters\SettingsCluster;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\PaymentMethod;
use Modules\Treasury\Filament\Pages\TreasurySettingsPage;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\TreasuryServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Configuración → Tesorería»
 */
final class TreasurySettingsPageTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel(pages: [TreasurySettingsPage::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
    }

    public function test_it_sits_in_the_settings_cluster_in_its_own_slot(): void
    {
        $this->assertSame(SettingsCluster::class, TreasurySettingsPage::getCluster());
        $this->assertSame(190, TreasurySettingsPage::getNavigationSort());
        $this->assertSame('Tesorería', TreasurySettingsPage::getNavigationLabel());
        $provider = new TreasuryServiceProvider($this->app);
        $this->assertSame(TreasurySettingsPage::class, $provider->getSettingsPage());
        $this->assertContains(TreasurySettingsPage::class, $provider->registerFilamentPages());
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function notManaging(): array
    {
        return ['nothing' => [[]], 'seeing and closing' => [[TreasuryPermissions::VIEW_ANY, TreasuryPermissions::CLOSE]]];
    }

    /**
     * @param  list<string>  $permissions
     */
    #[DataProvider('notManaging')]
    public function test_only_whoever_manages_the_treasury_opens_it(array $permissions): void
    {
        $this->actingAs($this->userWith(...$permissions));

        Livewire::test(TreasurySettingsPage::class)->assertForbidden();
    }

    public function test_the_month_and_the_accounts_are_saved(): void
    {
        $bank = $this->anAccount();
        $doubts = $this->anAccount('Por aclarar', AccountType::Cash);
        $this->anAccount('Antigua', isActive: false);

        Livewire::test(TreasurySettingsPage::class)
            ->assertFormSet(['fiscal_year_start_month' => 1])
            ->assertDontSee('Antigua')
            ->fillForm(['fiscal_year_start_month' => 9, 'payment_accounts' => ['transfer' => $bank->id, 'card' => $bank->id], 'unclassified_account' => $doubts->id])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Ajustes guardados');

        $settings = app(TreasurySettingsInterface::class)->current();
        $this->assertSame(9, $settings->startMonth->value);
        $this->assertSame($bank->id, $settings->accountFor(PaymentMethod::Transfer));
        $this->assertNull($settings->accountFor(PaymentMethod::Cash));
        $this->assertSame($doubts->id, $settings->unclassifiedAccountId);
    }

    public function test_with_a_fiscal_year_the_month_is_only_shown(): void
    {
        $bank = $this->anAccount();
        $this->firstYear(opening: $this->opening([$bank->id => 0]));

        Livewire::test(TreasurySettingsPage::class)
            ->assertFormFieldDisabled('fiscal_year_start_month')
            ->assertSee('No se puede cambiar porque ya hay ejercicios.')
            ->set('data.fiscal_year_start_month', 9)
            ->fillForm(['payment_accounts' => ['cash' => $bank->id]])
            ->call('save')
            ->assertNotified('Ajustes guardados');

        $settings = app(TreasurySettingsInterface::class)->current();
        $this->assertSame(1, $settings->startMonth->value);
        $this->assertSame($bank->id, $settings->accountFor(PaymentMethod::Cash));
    }

    public function test_the_account_for_doubts_is_not_that_of_a_payment_method(): void
    {
        $bank = $this->anAccount();

        Livewire::test(TreasurySettingsPage::class)
            ->fillForm(['payment_accounts' => ['transfer' => $bank->id], 'unclassified_account' => $bank->id])
            ->call('save')
            ->assertHasFormErrors(['unclassified_account']);

        $this->assertSame([], app(TreasurySettingsInterface::class)->current()->accountIds());
    }
}
