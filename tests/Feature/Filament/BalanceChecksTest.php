<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Actions\RowDetailsAction;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\Services\AccountServiceInterface;
use Modules\Treasury\Application\Services\BalanceCheckServiceInterface;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\BalanceCheck;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountRefusal;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\BalanceCheckRefusal;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ListTreasuryAccounts;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ManageBalanceChecks;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Support\BalanceCheckActions;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\FiscalYearActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsNotices;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Comprobar saldo», from the accounts, and «Comprobaciones» of each one
 */
final class BalanceChecksTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsNotices;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private Account $bank;

    private Account $cash;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, FiscalYearResource::class, TreasuryAccountResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->bank = $this->anAccount();
        $this->cash = $this->anAccount('Caja', AccountType::Cash);
        $this->year = $this->firstYear('2026-01-01', $this->opening([$this->bank->id => 100_000, $this->cash->id => 5_000]));
    }

    public function test_every_refusal_has_its_text(): void
    {
        foreach (BalanceCheckRefusal::cases() as $refusal) {
            $this->assertStringNotContainsString('treasury::', BalanceCheckActions::refusal($refusal));
        }
        $this->assertStringNotContainsString('treasury::', TreasuryAccountResource::refusal(AccountRefusal::HasBalanceChecks));
        $this->assertStringNotContainsString('treasury::', FiscalYearActions::refusal(FiscalYearRefusal::HasBalanceChecks));
    }

    public function test_the_ledger_is_told_once_what_there_is_has_been_written(): void
    {
        $this->anEntry(cents: 1_000, on: '2026-06-01', accountId: $this->cash->id);

        Livewire::test(ListTreasuryAccounts::class)
            ->mountAction($this->checkOf($this->cash))
            ->assertSchemaStateSet(['checked_on' => '2026-06-15'])
            ->assertMountedActionModalDontSee('En el libro')
            ->fillForm(['real' => '36,50'])
            ->assertMountedActionModalSee(['En el libro', '40,00 €', 'Hay 3,50 € menos que en el libro'])
            // Before that entry
            ->fillForm(['checked_on' => '2026-05-31'])
            ->assertMountedActionModalSee(['50,00 €', 'Hay 13,50 € menos que en el libro'])
            ->fillForm(['real' => '50'])
            ->assertMountedActionModalSee('Sin diferencia')
            ->fillForm(['real' => 'mucho'])
            ->assertMountedActionModalDontSee('En el libro');
    }

    public function test_one_that_squares_is_saved_and_told(): void
    {
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        $this->actingAs($user);

        Livewire::test(ListTreasuryAccounts::class)
            ->assertTableColumnStateSet('squared_on', 'Sin comprobar', $this->cash->id)
            ->callAction($this->checkOf($this->cash), ['real' => '50', 'note' => 'Contado entre dos'])
            ->assertHasNoFormErrors()
            ->assertTableColumnStateSet('squared_on', '15/06/2026', $this->cash->id);

        $this->assertSame(['Comprobación guardada: el saldo cuadra con el libro'], $this->notices());
        $this->assertDatabaseHas('treasury_balance_checks', [
            'account_id' => $this->cash->id, 'real_cents' => 5_000, 'book_cents' => 5_000, 'note' => 'Contado entre dos', 'checked_by' => $user->id,
        ]);
    }

    public function test_one_with_a_difference_is_saved_told_and_leads_to_the_ledger(): void
    {
        Livewire::test(ManageBalanceChecks::class, ['record' => $this->bank->id])
            ->callAction(BalanceCheckActions::CHECK, ['real' => '1.020', 'checked_on' => '2026-06-14'])
            ->assertHasNoFormErrors()
            ->assertSee(['14/06/2026', '1.020,00 €', '1.000,00 €', '+20,00 €', 'Ninguna comprobación cuadra con el libro.']);

        $this->assertSame(['Comprobación guardada. Hay 20,00 € más que en el libro'], $this->notices());
        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_what_leads_to_the_entries_shows_those_of_the_account_and_the_year(): void
    {
        $check = $this->model($this->aCheck($this->cash, 0));
        $page = Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id]);
        $url = $this->tableOf($page)->getAction(BalanceCheckActions::ENTRIES)?->record($check)->getUrl();
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);
        $mine = $this->anEntry(cents: 1, on: '2026-02-01', accountId: $this->cash->id, concept: 'De la caja');
        $this->anEntry(cents: 1, on: '2026-02-01', accountId: $this->bank->id, concept: 'Del banco');

        $this->assertSame(TreasuryEntryResource::getUrl(), strtok((string) $url, '?'));
        Livewire::withQueryParams($query)->test(ListTreasuryEntries::class)->assertSee($mine->concept)->assertDontSee('Del banco');
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function wrong(): array
    {
        return [
            'nothing written' => [['real' => ''], 'real'],
            'not an amount' => [['real' => 'mucho'], 'real'],
            'less than nothing in a box' => [['real' => '-1'], 'real'],
            'tomorrow' => [['real' => '50', 'checked_on' => '2026-06-16'], 'checked_on'],
            'before the first year' => [['real' => '50', 'checked_on' => '2025-12-31'], 'checked_on'],
            'too long a note' => [['real' => '50', 'note' => str_repeat('x', BalanceCheck::NOTE_MAX_LENGTH + 1)], 'note'],
        ];
    }

    /**
     * @param  array<string, string>  $data
     */
    #[DataProvider('wrong')]
    public function test_what_is_not_valid_is_said_beside_its_field(array $data, string $field): void
    {
        Livewire::test(ListTreasuryAccounts::class)
            ->callAction($this->checkOf($this->cash), $data)
            ->assertHasFormErrors([$field]);

        $this->assertDatabaseCount('treasury_balance_checks', 0);
    }

    public function test_a_bank_may_be_overdrawn(): void
    {
        Livewire::test(ListTreasuryAccounts::class)->callAction($this->checkOf($this->bank), ['real' => '-20'])->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_balance_checks', ['real_cents' => -2_000]);
    }

    public function test_what_cannot_be_checked_is_told_instead_of_opening_the_dialog(): void
    {
        // Checked before it was chosen for that
        $this->aCheck($this->bank, 0);
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], $this->bank->id));

        Livewire::test(ListTreasuryAccounts::class)
            ->assertTableColumnStateSet('squared_on', '—', $this->bank->id)
            ->assertDontSee('el 01/03/2026')
            ->mountAction($this->checkOf($this->bank))
            ->assertNotified(BalanceCheckActions::refusal(BalanceCheckRefusal::NotARealAccount))
            ->assertActionNotMounted($this->checkOf($this->bank));
    }

    public function test_a_ledger_that_changes_with_the_dialog_open_is_told_and_compared_again(): void
    {
        $page = Livewire::test(ListTreasuryAccounts::class)->mountAction($this->checkOf($this->cash))->fillForm(['real' => '50']);
        $this->anEntry(cents: 1_000, on: '2026-06-01', accountId: $this->cash->id);

        $page->callMountedAction()
            ->assertNotified(BalanceCheckActions::refusal(BalanceCheckRefusal::LedgerChanged))
            ->assertMountedActionModalSee(['40,00 €', 'Hay 10,00 € más que en el libro']);
        $this->assertDatabaseCount('treasury_balance_checks', 0);

        // Seen now, it is saved
        $page->callMountedAction()->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_balance_checks', ['real_cents' => 5_000, 'book_cents' => 4_000]);
    }

    public function test_the_list_tells_the_difference_now_and_the_one_when_checked(): void
    {
        $entry = $this->anEntry(cents: 1_000, on: '2026-02-01', accountId: $this->cash->id);
        $squared = $this->model($this->aCheck($this->cash, 4_000, '2026-03-01'));
        $first = $this->model($this->aCheck($this->cash, 1, '2026-03-02'));
        $second = $this->model($this->aCheck($this->cash, 4_000, '2026-03-02'));
        $page = fn (): Testable => Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id]);

        $page()
            ->assertSee('Última comprobación sin diferencia: 02/03/2026.')
            ->assertCanSeeTableRecords([$second, $first, $squared], inOrder: true)
            ->assertTableColumnStateSet('difference', 'Sin diferencia', $squared)
            ->assertTableColumnHasDescription('difference', 'Hay otra más reciente de ese día', $first)
            ->assertDontSee('Al comprobarlo');

        app(EntryServiceInterface::class)->delete($entry->id, null);

        $page()
            ->assertSee('Ninguna comprobación cuadra con el libro.')
            ->assertTableColumnStateSet('book', '50,00 €', $squared)
            ->assertTableColumnStateSet('difference', '-10,00 €', $squared)
            ->assertTableColumnHasDescription('difference', 'Al comprobarlo: sin diferencia', $squared);
    }

    public function test_the_accounts_tell_a_difference_found_after_the_last_day_that_squared(): void
    {
        $this->aCheck($this->cash, 5_000, '2026-02-28');
        $this->aCheck($this->cash, 4_650, '2026-03-31');
        $this->aCheck($this->bank, 1, '2026-03-31');

        Livewire::test(ListTreasuryAccounts::class)
            ->assertTableColumnStateSet('squared_on', '28/02/2026', $this->cash->id)
            ->assertTableColumnHasDescription('squared_on', '-3,50 € el 31/03/2026', $this->cash->id)
            ->assertTableColumnStateSet('squared_on', 'Sin cuadrar', $this->bank->id);
    }

    public function test_the_table_fits(): void
    {
        $table = $this->tableOf(Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id]));
        $group = $table->getRecordActions()[0];

        $this->assertSame(
            ['checked_on' => 'sm', 'real' => null, 'book' => 'md', 'difference' => null, 'checked_by' => 'xl', 'note' => '2xl', 'created_at' => '2xl'],
            array_map(static fn (Column $column): ?string => $column->getVisibleFrom(), $table->getColumns()),
        );
        $this->assertCount(1, $table->getRecordActions());
        $this->assertInstanceOf(ActionGroup::class, $group);
        $this->assertSame([RowDetailsAction::NAME, BalanceCheckActions::ENTRIES, 'delete'], array_keys($group->getFlatActions()));
    }

    public function test_only_those_of_the_account_are_listed(): void
    {
        $mine = $this->model($this->aCheck($this->cash, 0));
        $other = $this->model($this->aCheck($this->bank, 0));

        Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$other]);
        Livewire::test(ManageBalanceChecks::class, ['record' => '019b0000-0000-7000-8000-000000000000'])->assertNotFound();
    }

    public function test_one_is_deleted_with_the_box_ticked_and_what_it_said_is_kept(): void
    {
        $actor = $this->userWith(TreasuryPermissions::MANAGE);
        $actor->forceFill(['display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        $older = $this->model($this->aCheck($this->cash, 5_000));
        // Made by nobody: whoever manages the treasury deletes those of others too
        $check = $this->model($this->aCheck($this->cash, 4_650, note: 'Falta un tique'));
        $row = TestAction::make(DeleteAction::class)->table($check);

        Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])
            ->assertActionHidden(ChangeHistory::DELETED_BALANCE_CHECKS)
            ->callAction($row, ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        $this->assertDatabaseCount('treasury_balance_checks', 2);

        Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])
            ->callAction($row, ['confirmation' => true])
            // The one before it of the day counts again
            ->assertSee('Última comprobación sin diferencia: 01/03/2026.')
            ->assertDontSee('Hay otra más reciente de ese día')
            ->assertCanSeeTableRecords([$older])
            ->mountAction(ChangeHistory::DELETED_BALANCE_CHECKS)
            ->assertMountedActionModalSee(['Comprobación borrada', 'Día: 01/03/2026', 'Saldo real: 46,50 €', 'En el libro al comprobarlo: 50,00 €', 'Falta un tique', 'Marta']);
        // Each account has its own
        Livewire::test(ManageBalanceChecks::class, ['record' => $this->bank->id])->assertActionHidden(ChangeHistory::DELETED_BALANCE_CHECKS);
    }

    public function test_what_was_deleted_tells_who_had_made_it_with_the_name_there_is_now(): void
    {
        $maker = UserModel::factory()->create(['name' => 'Ana Ejemplo', 'display_name' => 'Ana']);
        $check = $this->aCheck($this->cash, 4_650, actorId: $maker->id);
        app(BalanceCheckServiceInterface::class)->delete($check->id, $this->userWith(TreasuryPermissions::MANAGE)->id);
        $deleted = fn (): Testable => Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])->mountAction(ChangeHistory::DELETED_BALANCE_CHECKS);

        $deleted()->assertMountedActionModalSee(['Hecha por: Ana →', 'Hecha el: 15/06/2026 12:00 →']);
        // Only the account is kept, never its name
        $this->assertStringNotContainsString('Ana', (string) json_encode(TreasuryChangeModel::query()->where('subject_type', 'balance_check')->sole()->changes));

        $maker->forceFill(['display_name' => 'Ana María'])->save();
        $deleted()->assertMountedActionModalSee('Hecha por: Ana María →');
        $maker->delete();
        $deleted()->assertMountedActionModalSee('Hecha por: Ana María →');
        $maker->forceDelete();
        $deleted()->assertMountedActionModalSee('Hecha por: Sin autor registrado →');
    }

    public function test_the_trace_is_still_seen_once_the_account_is_deleted_too(): void
    {
        $new = $this->anAccount('Nueva');
        Livewire::test(ListTreasuryAccounts::class)->assertActionHidden(ChangeHistory::DELETED_BALANCE_CHECKS);
        app(BalanceCheckServiceInterface::class)->delete($this->aCheck($new, 777)->id, null);
        app(AccountServiceInterface::class)->delete($new->id);

        Livewire::test(ListTreasuryAccounts::class)
            ->mountAction(ChangeHistory::DELETED_BALANCE_CHECKS)
            ->assertMountedActionModalSee(['Cuenta: Nueva →', 'Saldo real: 7,77 €']);
    }

    public function test_more_accounts_ask_the_database_no_more(): void
    {
        $queries = static function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListTreasuryAccounts::class)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->anEntry(on: '2026-02-01', accountId: $this->bank->id);
        $this->aCheck($this->bank, 1);
        $this->aCheck($this->cash, 1);
        $queries();
        $few = $queries();

        foreach (range(1, 5) as $number) {
            $account = $this->anAccount('Cuenta '.$number);
            $this->anEntry(on: '2026-02-01', accountId: $account->id);
            $this->aCheck($account, $number, '2026-03-0'.$number);
            $this->anAccount('Sin usar '.$number);
        }

        $this->assertSame($few, $queries());
    }

    public function test_one_of_a_closed_year_is_not_deleted_and_it_is_told_why(): void
    {
        $check = $this->model($this->aCheck($this->cash, 0));
        $row = TestAction::make(DeleteAction::class)->table($check);
        $open = Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])->mountAction($row)->fillForm(['confirmation' => true]);
        $this->closed($this->year);

        // With the dialog open already
        $open->callMountedAction()->assertNotified(BalanceCheckActions::refusal(BalanceCheckRefusal::YearNotOpen));
        Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])
            ->mountAction($row)
            ->assertNotified(BalanceCheckActions::refusal(BalanceCheckRefusal::YearNotOpen))
            ->assertActionNotMounted($row);
        $this->assertDatabaseCount('treasury_balance_checks', 1);
    }

    public function test_what_is_deleted_with_its_dialog_open_is_told(): void
    {
        $check = $this->aCheck($this->cash, 0);
        $page = Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])->mountAction(TestAction::make(DeleteAction::class)->table($this->model($check)));
        app(BalanceCheckServiceInterface::class)->delete($check->id, null);
        $page->callMountedAction()->assertNotified('La comprobación ya no existe: alguien la ha borrado.');

        $new = $this->anAccount('Nueva');
        $list = Livewire::test(ListTreasuryAccounts::class)->mountAction($this->checkOf($new))->fillForm(['real' => '1']);
        $own = Livewire::test(ManageBalanceChecks::class, ['record' => $new->id])->mountAction(BalanceCheckActions::CHECK)->fillForm(['real' => '1']);
        TreasuryAccountModel::query()->whereKey($new->id)->delete();

        $list->callMountedAction()->assertNotified('La cuenta ya no existe: alguien la ha borrado.');
        $own->callMountedAction()->assertRedirect(TreasuryAccountResource::getUrl())->assertNotified('La cuenta ya no existe: alguien la ha borrado.');
        $this->assertDatabaseCount('treasury_balance_checks', 0);
    }

    public function test_an_account_switched_off_is_checked_too(): void
    {
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, isActive: false));

        Livewire::test(ListTreasuryAccounts::class)->callAction($this->checkOf($this->cash), ['real' => '50'])->assertHasNoFormErrors();

        $this->assertDatabaseCount('treasury_balance_checks', 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function onlySee(): array
    {
        return ['seeing' => [TreasuryPermissions::VIEW_ANY], 'closing' => [TreasuryPermissions::CLOSE]];
    }

    #[DataProvider('onlySee')]
    public function test_whoever_does_not_manage_the_treasury_only_looks(string $permission): void
    {
        $check = $this->model($this->aCheck($this->cash, 0));
        $this->actingAs($this->userWith($permission));

        Livewire::test(ListTreasuryAccounts::class)
            ->assertActionHidden($this->checkOf($this->cash))
            ->assertActionVisible(TestAction::make(BalanceCheckActions::LIST)->table($this->cash->id));
        Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])
            ->assertCanSeeTableRecords([$check])
            ->assertActionHidden(BalanceCheckActions::CHECK)
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($check));
    }

    public function test_without_a_permission_it_stays_out_of_reach(): void
    {
        $this->actingAs($this->userWith());

        Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id])->assertForbidden();
    }

    public function test_whoever_stops_managing_with_a_dialog_open_changes_nothing(): void
    {
        $check = $this->model($this->aCheck($this->cash, 0));
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $page = fn (): Testable => Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id]);
        $making = $page()->mountAction(BalanceCheckActions::CHECK)->fillForm(['real' => '50']);
        $deleting = $page()->mountAction(TestAction::make(DeleteAction::class)->table($check))->fillForm(['confirmation' => true]);

        $this->stopManaging($user);
        $making->call('callMountedAction');
        $deleting->call('callMountedAction');

        $this->assertSame([$check->id], TreasuryBalanceCheckModel::query()->pluck('id')->all());
    }

    public function test_a_read_only_impersonation_looks_and_changes_nothing(): void
    {
        $check = $this->model($this->aCheck($this->cash, 0));
        app(BalanceCheckServiceInterface::class)->delete($this->aCheck($this->cash, 0)->id, null);
        $actor = $this->userWith(TreasuryPermissions::MANAGE);
        $actor->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $actor, ImpersonationMode::ReadOnly, 'log-id');
        $refused = __('filament.impersonation_read_only.refused', ['name' => 'Marta']);
        $page = fn (): Testable => Livewire::test(ManageBalanceChecks::class, ['record' => $this->cash->id]);

        $page()->callAction(BalanceCheckActions::CHECK, ['real' => '50'])->assertNotified($refused);
        $page()->callAction(TestAction::make(DeleteAction::class)->table($check), ['confirmation' => true])->assertNotified($refused);
        $page()->mountAction(ChangeHistory::DELETED_BALANCE_CHECKS)->assertMountedActionModalSee('Comprobación borrada');

        $this->assertSame([$check->id], TreasuryBalanceCheckModel::query()->pluck('id')->all());
    }

    private function checkOf(Account $account): TestAction
    {
        return TestAction::make(BalanceCheckActions::CHECK)->table($account->id);
    }

    /**
     * @param  Testable<ManageBalanceChecks>  $page
     */
    private function tableOf(Testable $page): Table
    {
        return $page->instance()->getTable();
    }

    private function model(BalanceCheck $check): TreasuryBalanceCheckModel
    {
        return TreasuryBalanceCheckModel::query()->findOrFail($check->id);
    }
}
