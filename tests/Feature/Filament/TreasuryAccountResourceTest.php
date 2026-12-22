<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\CreateTreasuryAccount;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\EditTreasuryAccount;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ListTreasuryAccounts;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use Modules\Treasury\Tests\Support\ReadsNotices;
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
    use ReadsNotices;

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
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['card' => $bank->id], null));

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

    public function test_only_whoever_manages_them_changes_their_order(): void
    {
        $first = $this->anAccount('Banco');
        $second = $this->anAccount('Caja', AccountType::Cash);
        $order = static fn (): array => TreasuryAccountModel::query()->orderBy('sort')->pluck('name')->all();

        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY, TreasuryPermissions::CLOSE));
        Livewire::test(ListTreasuryAccounts::class)->call('reorderTable', [$second->id, $first->id]);
        $this->assertSame(['Banco', 'Caja'], $order());

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        Livewire::test(ListTreasuryAccounts::class)->call('reorderTable', [$second->id, $first->id]);
        $this->assertSame(['Caja', 'Banco'], $order());
    }

    public function test_a_page_left_open_undoes_nothing_somebody_else_changed_meanwhile(): void
    {
        $bank = $this->anAccount();
        $page = Livewire::test(EditTreasuryAccount::class, ['record' => $bank->id])->fillForm(['name' => 'Banco principal']);
        $this->editAccount($bank->id, new AccountDataDTO('Banco', AccountType::Bank, self::IBAN));

        $page->call('save')->assertNotified('Alguien ha cambiado la cuenta mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo está.');

        $this->assertDatabaseHas('treasury_accounts', ['id' => $bank->id, 'name' => 'Banco', 'iban' => self::IBAN]);
    }

    public function test_it_is_saved_twice_from_the_same_page_whatever_its_place_in_the_list(): void
    {
        $bank = $this->anAccount();
        $page = Livewire::test(EditTreasuryAccount::class, ['record' => $bank->id]);
        // Its place is nobody's edit: it is dragged in the list
        $this->model($bank)->update(['sort' => 7]);

        $page->fillForm(['name' => 'Uno'])->call('save')->assertHasNoFormErrors()
            ->fillForm(['name' => 'Dos'])->call('save')->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_accounts', ['id' => $bank->id, 'name' => 'Dos', 'sort' => 7]);
    }

    public function test_one_deleted_while_its_change_waits_is_told(): void
    {
        $account = $this->anAccount();
        $page = Livewire::test(EditTreasuryAccount::class, ['record' => $account->id])->fillForm(['name' => 'Otro']);
        $this->app->instance(TreasuryWriteLock::class, new MeanwhileWriteLock(static function () use ($account): void {
            TreasuryAccountModel::query()->whereKey($account->id)->delete();
        }));

        $page->call('save')->assertNotified('La cuenta ya no existe: alguien la ha borrado.');
    }

    public function test_whoever_deletes_one_from_its_page_is_not_told_that_somebody_did(): void
    {
        $record = $this->anAccount();

        Livewire::test(EditTreasuryAccount::class, ['record' => $record->id])
            ->callAction(DeleteAction::class, ['confirmation' => true])
            ->assertRedirect(TreasuryAccountResource::getUrl());
        $this->assertSame([__('filament-actions::delete.single.notifications.deleted.title')], $this->notices());
        $this->assertDatabaseMissing('treasury_accounts', ['id' => $record->id]);
    }

    public function test_one_deleted_while_its_page_was_open_is_told_and_leads_to_the_list(): void
    {
        $record = $this->anAccount();
        $page = Livewire::test(EditTreasuryAccount::class, ['record' => $record->id])->fillForm(['name' => 'Otro']);
        TreasuryAccountModel::query()->whereKey($record->id)->delete();

        $page->call('save')->assertRedirect(TreasuryAccountResource::getUrl())->assertNotified('La cuenta ya no existe: alguien la ha borrado.');
    }

    public function test_whoever_stops_managing_with_a_page_open_changes_nothing(): void
    {
        $bank = $this->anAccount();
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $create = Livewire::test(CreateTreasuryAccount::class)->fillForm(['name' => 'Otra']);
        $edit = Livewire::test(EditTreasuryAccount::class, ['record' => $bank->id])->fillForm(['name' => 'Otra']);

        $this->stopManaging($user);
        $this->assertTrue(TreasuryAccountResource::canViewAny());

        $create->call('create')->assertForbidden();
        $edit->call('save')->assertForbidden();
        $this->assertSame(['Banco'], TreasuryAccountModel::query()->pluck('name')->all());
    }

    public function test_a_read_only_impersonation_changes_nothing(): void
    {
        $first = $this->anAccount('Banco');
        $second = $this->anAccount('Caja', AccountType::Cash);
        $actor = $this->userWith(TreasuryPermissions::MANAGE);
        $actor->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $actor, ImpersonationMode::ReadOnly, 'log-id');
        $refused = __('filament.impersonation_read_only.refused', ['name' => 'Marta']);

        Livewire::test(CreateTreasuryAccount::class)->fillForm(['name' => 'Otra'])->call('create')->assertNotified($refused);
        Livewire::test(EditTreasuryAccount::class, ['record' => $first->id])->fillForm(['name' => 'Otra'])->call('save')->assertNotified($refused);
        Livewire::test(ListTreasuryAccounts::class)->call('reorderTable', [$second->id, $first->id])->assertNotified($refused);
        Livewire::test(ListTreasuryAccounts::class)
            ->callAction(TestAction::make(DeleteAction::class)->table($this->model($first)), ['confirmation' => true])
            ->assertNotified($refused);

        $this->assertSame(['Banco', 'Caja'], TreasuryAccountModel::query()->orderBy('sort')->pluck('name')->all());
    }

    private function model(Account $account): TreasuryAccountModel
    {
        return TreasuryAccountModel::query()->findOrFail($account->id);
    }
}
