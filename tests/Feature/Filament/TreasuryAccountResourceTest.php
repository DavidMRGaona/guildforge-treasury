<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Filament\Support\PanelNavigationGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\CreateTreasuryAccount;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\EditTreasuryAccount;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ListTreasuryAccounts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Catálogos → Cuentas de tesorería»
 */
final class TreasuryAccountResourceTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    private const string IBAN = 'ES9121000418450200051332';

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryAccountResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
    }

    public function test_it_sits_in_the_catalogues_group_in_its_own_slot(): void
    {
        $this->assertSame(PanelNavigationGroup::Catalogues->getLabel(), TreasuryAccountResource::getNavigationGroup());
        $this->assertSame(60, TreasuryAccountResource::getNavigationSort());
        $this->assertSame('Cuentas de tesorería', TreasuryAccountResource::getNavigationLabel());
    }

    public function test_without_a_permission_it_stays_out_of_reach(): void
    {
        $account = $this->model($this->anAccount());
        $this->actingAs($this->userWith());

        $this->assertFalse(TreasuryAccountResource::canViewAny());
        Livewire::test(ListTreasuryAccounts::class)->assertForbidden();
        Livewire::test(EditTreasuryAccount::class, ['record' => $account->id])->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function onlySee(): array
    {
        return ['seeing' => [TreasuryPermissions::VIEW_ANY], 'closing' => [TreasuryPermissions::CLOSE]];
    }

    #[DataProvider('onlySee')]
    public function test_whoever_does_not_manage_them_only_looks(string $permission): void
    {
        $account = $this->model($this->anAccount(iban: self::IBAN));
        $this->actingAs($this->userWith($permission));

        Livewire::test(ListTreasuryAccounts::class)
            ->assertCanSeeTableRecords([$account])
            ->assertSee('ES•• •••• 1332')
            ->assertDontSee(self::IBAN);
        Livewire::test(CreateTreasuryAccount::class)->assertForbidden();
        Livewire::test(EditTreasuryAccount::class, ['record' => $account->id])->assertForbidden();
        $this->assertFalse(TreasuryAccountResource::canDelete($account));
        $this->assertFalse(TreasuryAccountResource::canReorder());
    }

    public function test_a_bank_is_added_with_its_iban(): void
    {
        Livewire::test(CreateTreasuryAccount::class)
            ->fillForm(['name' => ' Banco ', 'type' => 'bank', 'iban' => 'es91 2100 0418 4502 0005 1332'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_accounts', ['name' => 'Banco', 'type' => 'bank', 'iban' => self::IBAN, 'is_active' => true]);
    }

    public function test_a_cash_box_has_no_iban_to_fill(): void
    {
        Livewire::test(CreateTreasuryAccount::class)
            ->fillForm(['name' => 'Caja', 'type' => 'cash'])
            ->assertFormFieldHidden('iban')
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_accounts', ['name' => 'Caja', 'type' => 'cash', 'iban' => null]);
    }

    public function test_what_is_not_valid_is_said_beside_its_field(): void
    {
        $this->anAccount('Banco');

        Livewire::test(CreateTreasuryAccount::class)
            ->fillForm(['name' => "\u{00A0}", 'iban' => 'ES00'])
            ->call('create')
            ->assertHasFormErrors(['name', 'iban']);
        Livewire::test(CreateTreasuryAccount::class)
            ->fillForm(['name' => 'BANCO'])
            ->call('create')
            ->assertHasFormErrors(['name' => 'Ya hay otra cuenta con este nombre.']);

        $this->assertDatabaseCount('treasury_accounts', 1);
    }

    public function test_one_the_settings_use_is_not_switched_off(): void
    {
        $bank = $this->anAccount();
        app(TreasurySettingsInterface::class)->save(new TreasurySettings(StartMonth::of(1), ['card' => $bank->id], null));

        Livewire::test(EditTreasuryAccount::class, ['record' => $bank->id])
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasFormErrors(['is_active']);

        $this->assertTrue($this->model($bank)->is_active);
    }

    public function test_an_unused_account_is_deleted_with_the_box_ticked_and_a_used_one_is_not_offered(): void
    {
        $bank = $this->anAccount();
        $cash = $this->anAccount('Caja', AccountType::Cash);
        $this->firstYear(opening: $this->opening([$bank->id => 100, $cash->id => 0]));

        Livewire::test(ListTreasuryAccounts::class)
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($this->model($bank)))
            ->callAction(TestAction::make(DeleteAction::class)->table($this->model($cash)), ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        $this->assertDatabaseCount('treasury_accounts', 2);

        Livewire::test(ListTreasuryAccounts::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($this->model($cash)), ['confirmation' => true]);
        $this->assertSame(['Banco'], TreasuryAccountModel::query()->pluck('name')->all());
    }

    private function model(Account $account): TreasuryAccountModel
    {
        return TreasuryAccountModel::query()->findOrFail($account->id);
    }
}
