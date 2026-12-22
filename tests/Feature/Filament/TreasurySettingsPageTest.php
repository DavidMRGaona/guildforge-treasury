<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Clusters\SettingsCluster;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\PaymentMethod;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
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
            ->call('save')
            ->assertHasFormErrors(['fiscal_year_start_month'])
            ->assertSee('El mes de inicio ya no se puede cambiar: hay ejercicios.')
            // Back to the one in force, so the rest can be saved
            ->assertFormSet(['fiscal_year_start_month' => 1])
            ->fillForm(['payment_accounts' => ['cash' => $bank->id]])
            ->call('save')
            ->assertNotified('Ajustes guardados');

        $settings = app(TreasurySettingsInterface::class)->current();
        $this->assertSame(1, $settings->startMonth->value);
        $this->assertSame($bank->id, $settings->accountFor(PaymentMethod::Cash));
    }

    public function test_a_page_left_open_undoes_nothing_somebody_else_saved_meanwhile(): void
    {
        $bank = $this->anAccount();
        $page = Livewire::test(TreasurySettingsPage::class);
        $this->saveSettings(new TreasurySettings(StartMonth::of(9), ['transfer' => $bank->id], null));

        $page->fillForm(['payment_accounts' => ['card' => $bank->id]])
            ->call('save')
            ->assertNotified('Alguien ha cambiado los ajustes mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo están.');

        $settings = app(TreasurySettingsInterface::class)->current();
        $this->assertSame([9, $bank->id, null], [$settings->startMonth->value, $settings->accountFor(PaymentMethod::Transfer), $settings->accountFor(PaymentMethod::Card)]);
    }

    public function test_it_is_saved_twice_from_the_same_page(): void
    {
        $bank = $this->anAccount();

        Livewire::test(TreasurySettingsPage::class)
            ->fillForm(['fiscal_year_start_month' => 9])
            ->call('save')
            ->assertNotified('Ajustes guardados')
            ->fillForm(['payment_accounts' => ['card' => $bank->id]])
            ->call('save')
            ->assertNotified('Ajustes guardados');

        $settings = app(TreasurySettingsInterface::class)->current();
        $this->assertSame([9, $bank->id], [$settings->startMonth->value, $settings->accountFor(PaymentMethod::Card)]);
    }

    public function test_whoever_stops_managing_with_the_page_open_changes_nothing(): void
    {
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $page = Livewire::test(TreasurySettingsPage::class)->fillForm(['fiscal_year_start_month' => 9]);

        $this->stopManaging($user);

        $page->call('save')->assertForbidden();
        $this->assertSame(1, app(TreasurySettingsInterface::class)->current()->startMonth->value);
    }

    public function test_a_read_only_impersonation_changes_nothing(): void
    {
        $actor = $this->userWith(TreasuryPermissions::MANAGE);
        $actor->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $actor, ImpersonationMode::ReadOnly, 'log-id');

        Livewire::test(TreasurySettingsPage::class)
            ->fillForm(['fiscal_year_start_month' => 9])
            ->call('save')
            ->assertNotified(__('filament.impersonation_read_only.refused', ['name' => 'Marta']));

        $this->assertSame(1, app(TreasurySettingsInterface::class)->current()->startMonth->value);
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
