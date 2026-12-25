<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Payments\PaymentNotice;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\NameMatchDTO;
use Modules\Treasury\Application\Services\NameSearchInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\TextPlace;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Filament\Pages\RemoveNamePage;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\PrintAnnualAccounts;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryChangeModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * «Tesorería → Quitar un nombre»
 */
final class RemoveNamePageTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use FollowsPayments;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([
            TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryBudgetResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class,
            TreasuryStatementLineResource::class, FiscalYearResource::class, TreasuryAccountResource::class, TreasuryCategoryResource::class,
        ], [RemoveNamePage::class]);
        $this->admin = $this->actingAsPanelAdmin();
    }

    public function test_only_the_administration_opens_it(): void
    {
        $this->get(RemoveNamePage::getUrl())->assertOk();

        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY, TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));
        $this->get(RemoveNamePage::getUrl())->assertForbidden();
        $this->assertFalse(RemoveNamePage::canAccess());
    }

    public function test_it_sits_under_the_treasury(): void
    {
        $this->assertSame(TreasuryEntryResource::getNavigationLabel(), RemoveNamePage::getNavigationParentItem());
        $this->assertSame(TreasuryEntryResource::getNavigationGroup(), RemoveNamePage::getNavigationGroup());
        $this->assertSame(59, RemoveNamePage::getNavigationSort());
    }

    public function test_nothing_is_shown_until_somebody_searches(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Regalo a Ana García');

        Livewire::test(RemoveNamePage::class)->assertSee('Escribe a quién buscas')->assertDontSee('Regalo');
        $this->searchFor('Zoila')->assertSee('Ningún texto lo nombra');
    }

    public function test_it_shows_each_text_with_where_it_is_and_what_to_think_of(): void
    {
        $this->travelTo('2027-02-10 10:00:00');
        $this->aYearWithALoan();
        $this->anEntry(on: '2026-03-02', concept: 'Regalo', vouchers: [new Voucher(null, 'https://example.org/ana-garcia.pdf')]);

        $this->searchFor('ana garcia')
            ->assertSee('Préstamo de Ana García')
            ->assertSee('Partida. Todavía queda por devolver')
            ->assertSee('Pendiente · 2026. Todavía sin saldar')
            ->assertSee('Concepto de una entrada · 01/03/2026')
            ->assertSee('Enlace de un justificante · 02/03/2026. Cámbialo en la entrada');
    }

    public function test_every_kind_of_thing_it_finds_can_be_shown(): void
    {
        $this->travelTo('2027-02-10 10:00:00');
        $year = $this->aYearWithALoan();
        $this->anActivity('Fiesta de Ana García');
        $this->aGrant(reference: 'Beca Ana García');
        $this->aCheck($this->anAccount('Caja de Ana García'), 0, '2026-12-31', 'La contó Ana García');
        $this->deleteEntry($this->anEntry(concept: 'Borrada de Ana García')->id);
        $this->approved($year);

        $page = $this->searchFor('Ana García')->assertHasNoErrors();

        foreach (['Actividad', 'Referencia de una subvención', 'Cuenta de tesorería', 'Nota de una comprobación de saldo · 31/12/2026', 'Cuentas cerradas · 2026, aprobado el 10/02/2027', 'Historial · entrada, 10/02/2027'] as $place) {
            $page->assertSee($place);
        }
    }

    public function test_everything_found_is_within_reach_without_changing_anything(): void
    {
        $year = $this->firstYear();
        foreach (range(1, 27) as $number) {
            $this->anEntry(concept: "Cuota {$number} de otra Ana García");
        }
        $this->aPending($year, concept: 'Cena de Ana García');

        $page = $this->searchFor('Ana García')->assertDontSee('Cena de Ana García');
        $first = $this->keys($page);
        $this->assertCount(25, $first);

        $page->call('gotoPage', 2)->assertSee('Cena de Ana García');
        $this->assertCount(3, $this->keys($page));
        $this->assertSame([], array_intersect($first, $this->keys($page)));

        $page->filterTable(RemoveNamePage::PLACE, 'pendings.concept')->assertSee('Cena de Ana García')->assertSee('Pendiente (1)');
        $keys = $this->keys($page);
        $this->assertCount(1, $keys);

        // What is left elsewhere is shown again
        $this->remove($page, $keys)->assertNotified();
        $this->assertCount(25, $this->keys($page));
        $this->assertDatabaseHas('treasury_pendings', ['concept' => 'Cena de [nombre retirado]']);
        $this->assertSame(27, TreasuryEntryModel::query()->where('concept', 'like', '%Ana García')->count());
    }

    public function test_what_is_ticked_in_another_page_goes_too(): void
    {
        $this->firstYear();
        foreach (range(1, 26) as $number) {
            $this->anEntry(concept: "Cuota {$number} de Ana García");
        }
        $page = $this->searchFor('Ana García');
        $first = $this->keys($page);
        $page->call('gotoPage', 2);

        $this->remove($page, [$first[0], ...$this->keys($page)])->assertNotified('Se ha quitado el nombre de 2 textos');
    }

    public function test_a_category_of_a_budget_says_which_one(): void
    {
        $year = $this->firstYear();
        $activity = $this->anActivity('Jornadas');
        $this->aDraft(BudgetOwner::fiscalYear($year->id));
        $this->aDraft(BudgetOwner::activity($activity->id));
        DB::table('treasury_budget_lines')->update(['category_name' => 'Premio Ana García']);

        $page = $this->searchFor('Ana García')
            ->assertSee('Partida de un presupuesto · 2026, versión 1')
            ->assertSee('Partida de un presupuesto · Jornadas, versión 1');
        $this->assertContains(TreasuryActivityResource::getUrl('view', ['record' => $activity->id]), array_column($this->rows($page), 'url'));
    }

    public function test_what_another_module_says_may_come_back(): void
    {
        InMemoryPaymentSource::install($this->app);
        $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accountsForPayments(), 0)));
        $this->followPayments();
        $this->paid(concept: 'Cuota de Ana García');
        $this->announce(PaymentNotice::Recorded);

        $rows = $this->rows($this->searchFor('Ana García'));

        $this->assertSame(array_fill(0, 2, 'Viene de otro módulo: si allí sigue igual, volverá a entrar'), array_column($rows, 'warning'));
    }

    public function test_a_text_where_no_mark_fits_cannot_be_ticked(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Al '.str_repeat('x', 197));

        $page = $this->searchFor('Al')->assertSee('No cabe ninguna marca en lugar del nombre');

        [$row] = array_values($this->rows($page));
        $this->assertFalse($page->instance()->getTable()->isRecordSelectable($row));
    }

    /** It is shown, and the page goes on working */
    public function test_a_text_that_cannot_be_read_is_told(): void
    {
        $this->firstYear();
        $id = $this->anEntry(concept: 'Lo que sea')->id;
        $this->app->instance(NameSearchInterface::class, new readonly class($id) implements NameSearchInterface
        {
            public function __construct(private string $id) {}

            public function find(array $names): array
            {
                return [new NameMatchDTO(TextPlace::EntryConcept, $this->id, 'Lo que sea', isUnreadable: true)];
            }
        });

        $page = $this->searchFor('Ana García')->assertSee('Lo que sea')->assertSee('Concepto de una entrada · 01/03/2026. La web no ha podido leer este texto');

        $this->remove($page, $this->keys($page))->assertNotified('Alguno de los textos elegidos solo se cambia a mano, donde está escrito. No se ha quitado nada.');
    }

    public function test_the_name_goes_from_what_is_ticked(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Regalo a Ana García');
        $this->anEntry(concept: 'Cena con Ana García');
        $page = $this->searchFor('Ana García');
        $keys = $this->keys($page);
        $this->assertCount(2, $keys);

        $this->remove($page, [$keys[0]])->assertNotified('Se ha quitado el nombre de 1 texto');

        $this->assertEqualsCanonicalizing(['Regalo a [nombre retirado]', 'Cena con Ana García'], TreasuryEntryModel::query()->pluck('concept')->all());
        $this->assertCount(1, $this->keys($page));
        $this->assertSame((string) $this->admin->id, TreasuryChangeModel::query()->where('action', 'name_removed')->sole()->actor_id);
    }

    public function test_it_asks_for_the_box_on_the_server_too(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Regalo a Ana García');
        $page = $this->searchFor('Ana García');

        $this->remove($page, $this->keys($page), ['confirmation' => false])->assertHasFormErrors(['confirmation']);

        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Regalo a Ana García']);
    }

    public function test_nothing_goes_when_a_text_changed_since_it_was_shown(): void
    {
        $this->firstYear();
        $entry = $this->anEntry(concept: 'Regalo a Ana García');
        $this->anEntry(concept: 'Cena con Ana García');
        $page = $this->searchFor('Ana García');
        $keys = $this->keys($page);
        TreasuryEntryModel::query()->whereKey($entry->id)->update(['concept' => 'Regalo a Ana García y a Luis']);

        $this->remove($page, $keys)->assertNotified('Alguno de los textos elegidos ha cambiado mientras tanto y no se ha quitado nada. Míralos otra vez.');

        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Cena con Ana García']);
    }

    public function test_a_link_cannot_be_ticked(): void
    {
        $this->firstYear();
        $this->anEntry(vouchers: [new Voucher(null, 'https://example.org/ana-garcia.pdf')]);
        $page = $this->searchFor('Ana García');

        [$row] = array_values($this->rows($page));
        $this->assertFalse($page->instance()->getTable()->isRecordSelectable($row));
        $this->remove($page, $this->keys($page))->assertNotified('Alguno de los textos elegidos solo se cambia a mano, donde está escrito. No se ha quitado nada.');
    }

    public function test_whoever_stops_being_of_the_administration_removes_nothing(): void
    {
        $this->firstYear();
        $this->anEntry(concept: 'Regalo a Ana García');
        $page = $this->searchFor('Ana García');
        $keys = $this->keys($page);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY, TreasuryPermissions::MANAGE));

        $page->set('selectedTableRecords', $keys)->assertForbidden();

        $this->assertDatabaseHas('treasury_entries', ['concept' => 'Regalo a Ana García']);
    }

    public function test_too_little_to_look_for_is_told_in_the_field(): void
    {
        Livewire::test(RemoveNamePage::class)->set('data.name', '-A-')->call('search')->assertHasErrors(['data.name']);
    }

    public function test_the_name_somebody_looks_for_is_not_in_the_address(): void
    {
        $this->firstYear();
        $this->assertStringNotContainsString('?', RemoveNamePage::getUrl());
        $this->assertSame([], array_filter((new \ReflectionClass(RemoveNamePage::class))->getProperty('searched')->getAttributes(), static fn (\ReflectionAttribute $attribute): bool => str_ends_with($attribute->getName(), '\\Url')));
    }

    public function test_the_accounts_say_that_a_name_was_taken_out(): void
    {
        $this->travelTo('2027-02-10 10:00:00');
        $year = $this->aYearWithALoan();
        $this->approved($year);
        $notice = 'El 10/02/2027 se retiró un nombre de estas cuentas. Las cifras no han cambiado.';
        Livewire::test(ViewClosing::class, ['record' => $year->id])->assertDontSee($notice);

        $page = $this->searchFor('Ana García');
        $this->remove($page, $this->keys($page))->assertNotified();

        Livewire::test(ViewClosing::class, ['record' => $year->id])->assertSee($notice)->assertDontSee('Ana García');
        Livewire::test(PrintAnnualAccounts::class, ['record' => $year->id])->assertSee($notice)->assertDontSee('Ana García');
    }

    public function test_it_fits_any_width(): void
    {
        $table = $this->searchFor('Ana García')->instance()->getTable();

        $this->assertSame(['text'], array_keys($table->getColumns()));
        $this->assertSame([], $table->getRecordActions());
    }

    private function aYearWithALoan(): FiscalYear
    {
        $year = $this->firstYear('2026-01-01', $this->opening([$this->anAccount()->id => 100_000]));
        $loan = $this->anEquityCategory('Préstamo de Ana García');
        $this->anEntry(EntryKind::Equity, 5_000, categoryId: $loan->id, movement: EquityMovement::LoanReceived, concept: 'Presta Ana García');
        $this->aPending($year, PendingDirection::Payable, concept: 'Cena de Ana García');

        return $year;
    }

    /**
     * @return Testable<RemoveNamePage>
     */
    private function searchFor(string $name): Testable
    {
        return Livewire::test(RemoveNamePage::class)->set('data.name', $name)->call('search');
    }

    /**
     * @param  Testable<RemoveNamePage>  $page
     * @return array<array-key, array<string, mixed>>
     */
    private function rows(Testable $page): array
    {
        $rows = $page->instance()->getTableRecords();
        $this->assertInstanceOf(LengthAwarePaginator::class, $rows);

        return $rows->getCollection()->all();
    }

    /**
     * @param  Testable<RemoveNamePage>  $page
     * @return list<string>
     */
    private function keys(Testable $page): array
    {
        return array_map(strval(...), array_keys($this->rows($page)));
    }

    /**
     * @param  Testable<RemoveNamePage>  $page
     * @param  list<string>  $keys
     * @param  array<string, bool>  $data
     * @return Testable<RemoveNamePage>
     */
    private function remove(Testable $page, array $keys, array $data = ['confirmation' => true]): Testable
    {
        return $page->set('selectedTableRecords', $keys)->callAction(TestAction::make(RemoveNamePage::REMOVE)->table()->bulk(), $data);
    }
}
