<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\Services\StatementImportServiceInterface;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ListStatementLines;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource\Pages\ManageStatementImports;
use Modules\Treasury\Filament\Support\StatementBalanceAction;
use Modules\Treasury\Filament\Support\StatementMatchActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Modules\Treasury\Tests\Support\ReadsNotices;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

final class StatementMatchesPanelTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use ImportsStatements;
    use InteractsWithModulePanel;
    use ReadsNotices;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private string $bank;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryAccountResource::class, TreasuryStatementLineResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->bank = $this->anAccount('Banco', iban: self::IBAN)->id;
        $this->year = $this->firstYear('2026-01-01', $this->opening([$this->bank => 10_000]));
    }

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();

        parent::tearDown();
    }

    public function test_a_line_is_matched_with_what_is_suggested(): void
    {
        $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank, concept: 'Luz de marzo');
        [$line] = $this->bankSays(['260306', -1_250, 'RECIBO LUZ']);

        $this->tray()
            ->assertSee('Puede ser: 04/03/2026 · Luz de marzo')
            ->mountAction($this->on(StatementMatchActions::MATCH, $line))
            ->assertMountedActionModalSee(['RECIBO LUZ', 'Coincide con el banco.'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(['Línea emparejada'], $this->notices());
        $this->tray()->assertCanNotSeeTableRecords([$line])
            ->set('activeTab', 'settled')->assertCanSeeTableRecords([$line])->assertSee('En el libro: 04/03/2026 · Luz de marzo');
    }

    public function test_what_does_not_add_up_is_told_and_refused(): void
    {
        $sales = $this->anEntry(EntryKind::Income, 10_000, '2026-03-04', $this->bank);
        $commission = $this->anEntry(EntryKind::Expense, 150, '2026-03-04', $this->bank);
        [$line] = $this->bankSays(['260304', 9_850, 'TPV']);

        $page = $this->tray()
            ->mountAction($this->on(StatementMatchActions::MATCH, $line))
            ->fillForm(['entries' => [$sales->id]])
            ->assertMountedActionModalSee('La diferencia con el banco es de -1,50 €.')
            ->callMountedAction();
        $this->assertSame(['Lo elegido no suma lo mismo que la línea del banco.'], $this->notices());

        $page->fillForm(['entries' => [$sales->id, $commission->id]])->callMountedAction()->assertHasNoFormErrors();
        $this->assertTrue($line->refresh()->isSettled());
    }

    public function test_an_entry_not_offered_is_not_taken(): void
    {
        $cash = $this->anEntry(cents: 1_000, on: '2026-03-04', accountId: $this->anAccount('Ahorro')->id);
        [$line] = $this->bankSays(['260304', -1_000, 'UNO']);

        $this->tray()
            ->mountAction($this->on(StatementMatchActions::MATCH, $line))
            ->fillForm(['entries' => [$cash->id]])
            ->callMountedAction()
            ->assertHasFormErrors(['entries.0']);
    }

    public function test_a_line_is_written_in_the_ledger(): void
    {
        [$line] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ']);

        $page = $this->tray()
            ->mountAction($this->on(StatementMatchActions::ENTER, $line))
            ->assertMountedActionModalDontSee('En el libro hay algo que se parece')
            ->callMountedAction()
            ->assertHasFormErrors(['concept' => 'required', 'category_id' => 'required']);
        $page->fillForm(['category_id' => $this->usual('Alquiler del local'), 'concept' => 'Luz de marzo'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertContains('Entrada apuntada', $this->notices());
        $entry = TreasuryEntryModel::query()->sole();
        $this->assertSame(['2026-03-04', -1_250, 'Luz de marzo', auth()->id()], [$entry->occurred_on->format('Y-m-d'), $entry->effect_cents, $entry->concept, $entry->created_by]);
    }

    /**
     * Without loading the page again, and as the browser does it: what was written last goes in the same
     * request as the button, and the dialog asks the page for its lines before this one is entered
     */
    #[DataProvider('whetherThereIsOneLikeIt')]
    public function test_a_line_leaves_the_tray_once_it_is_written(bool $hasSimilar): void
    {
        if ($hasSimilar) {
            $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank, concept: 'Luz de marzo');
        }

        [$line] = $this->bankSays(['260306', -1_250, 'RECIBO LUZ'], ['260307', -700, 'RECIBO AGUA']);
        $page = $this->tray()->assertSee(['RECIBO LUZ', 'RECIBO AGUA']);
        $hasSimilar ? $page->assertSee('Puede ser: 04/03/2026 · Luz de marzo') : $page->assertDontSee('Puede ser');
        $page->mountAction($this->on(StatementMatchActions::ENTER, $line));
        $this->entering($page, 'Luz otra vez')->assertDontSee(['RECIBO LUZ', 'Puede ser'])->assertSee('RECIBO AGUA');

        $this->assertContains('Entrada apuntada', $this->notices());
        $this->assertDatabaseCount('treasury_entries', $hasSimilar ? 2 : 1);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function whetherThereIsOneLikeIt(): array
    {
        return ['with one like it in the ledger' => [true], 'with none' => [false]];
    }

    /**
     * Where every line is shown, it says what it goes with now
     */
    public function test_a_line_written_says_its_entry_where_all_of_them_are(): void
    {
        [$line] = $this->bankSays(['260306', -1_250, 'RECIBO LUZ']);
        $page = $this->tray()->set('activeTab', 'all')->mountAction($this->on(StatementMatchActions::ENTER, $line));

        $this->entering($page, 'Luz de marzo')->assertSee(['RECIBO LUZ', '06/03/2026 · Luz de marzo']);
    }

    public function test_a_line_settles_something_pending_and_says_so_before(): void
    {
        $this->correct($this->opening([$this->bank => 0], [], [$this->pending(PendingDirection::Payable, 'Luz de diciembre', 12_000), $this->pending(PendingDirection::Receivable, 'Rifa', 5_000)]));
        $pending = TreasuryPendingModel::query()->where('concept', 'Luz de diciembre')->sole()->id;
        [$line, $next] = $this->bankSays(['260304', -9_000, 'RECIBO LUZ'], ['260305', -500, 'OTRO']);

        $page = $this->tray()
            ->mountAction($this->on(StatementMatchActions::ENTER, $line))
            ->assertMountedActionModalSee('Cobra o paga un pendiente')
            // Not what is to be collected
            ->assertFormFieldExists('settles_pending_id', static fn (Select $field): bool => array_keys($field->getOptions()) === [$pending])
            ->fillForm(['settles_pending_id' => $pending])
            // Only what the bank does not say is proposed
            ->assertSchemaStateSet(['amount' => '90,00', 'concept' => 'Luz de diciembre'])
            ->assertMountedActionModalSee(['90,00 €', '30,00 €'])
            ->fillForm(['settles_whole' => true])
            ->assertMountedActionModalSee('120,00 €')
            ->fillForm(['category_id' => $this->usual('Suministros')])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame([-9_000, -12_000, $pending], array_values(TreasuryEntryModel::query()->sole()->only(['effect_cents', 'settled_cents', 'settles_pending_id'])));
        $page->mountAction($this->on(StatementMatchActions::UNDO, $line))->assertMountedActionModalSee('Volverá a quedar pendiente lo que saldó.');

        // Nothing is left to be paid
        $this->tray()->mountAction($this->on(StatementMatchActions::ENTER, $next))->assertMountedActionModalDontSee('Cobra o paga un pendiente');
    }

    public function test_what_was_settled_meanwhile_is_told(): void
    {
        $this->correct($this->opening([$this->bank => 0], [], [$this->pending(PendingDirection::Payable, 'Luz de diciembre', 12_000)]));
        $pending = TreasuryPendingModel::query()->sole()->id;
        [$line] = $this->bankSays(['260304', -9_000, 'RECIBO LUZ']);
        $page = $this->tray()->mountAction($this->on(StatementMatchActions::ENTER, $line))->fillForm(['settles_pending_id' => $pending, 'category_id' => $this->usual('Suministros')]);
        $this->anEntry(cents: 10_000, on: '2026-03-01', categoryId: $this->usual('Suministros'), settles: $pending);

        $page->callMountedAction()->assertHasNoFormErrors();

        // 20 € were left of it, and not the 90 € it was going to settle
        $this->assertSame(-2_000, TreasuryEntryModel::query()->where('effect_cents', -9_000)->sole()->settled_cents);
        $this->assertStringContainsString('20,00 €', implode(' ', $this->notices()));
    }

    public function test_what_there_is_like_it_is_told_before_writing_it_again(): void
    {
        $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank, concept: 'Luz de marzo');
        [$line] = $this->bankSays(['260306', -1_250, 'RECIBO LUZ']);

        $this->tray()
            ->mountAction($this->on(StatementMatchActions::ENTER, $line))
            ->assertMountedActionModalSee(['En el libro hay algo que se parece', '04/03/2026 · Luz de marzo']);
    }

    public function test_the_text_of_the_bank_is_only_taken_when_asked(): void
    {
        [$line] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ']);

        $page = $this->tray()->mountAction($this->on(StatementMatchActions::ENTER, $line))->assertSchemaStateSet(['concept' => null]);
        $page->callAction(TestAction::make('useBankText')->schemaComponent('concept'))->assertSchemaStateSet(['concept' => 'RECIBO LUZ']);
    }

    public function test_the_next_one_like_it_starts_with_what_was_said(): void
    {
        [$march, $april] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ'], ['260404', -1_300, 'RECIBO LUZ']);
        $category = $this->usual('Alquiler del local');
        $this->matching()->enter($march->id, new StatementEntryDTO(EntryKind::Expense, 'Luz', $category, counterparty: 'Eléctrica'), null);

        $this->tray()->mountAction($this->on(StatementMatchActions::ENTER, $april))
            ->assertSchemaStateSet(['kind' => 'expense', 'concept' => 'Luz', 'category_id' => $category, 'counterparty' => null]);
    }

    public function test_a_transfer_says_where_it_comes_from(): void
    {
        $savings = $this->anAccount('Ahorro')->id;
        [$line] = $this->bankSays(['260304', 5_000, 'TRASPASO']);

        $this->tray()
            ->mountAction($this->on(StatementMatchActions::ENTER, $line))
            ->fillForm(['kind' => 'transfer'])
            ->assertMountedActionModalSee('De la cuenta')
            ->fillForm(['other_account_id' => $savings, 'concept' => 'Del ahorro'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame([$savings, $this->bank], [TreasuryEntryModel::query()->sole()->account_id, TreasuryEntryModel::query()->sole()->to_account_id]);
    }

    public function test_undoing_one_written_from_the_line_asks_for_the_box(): void
    {
        [$line] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ']);
        $this->matching()->enter($line->id, new StatementEntryDTO(EntryKind::Expense, 'Luz de marzo', $this->usual('Alquiler del local')), null);

        $page = $this->tray()->set('activeTab', 'settled')
            ->mountAction($this->on(StatementMatchActions::UNDO, $line))
            ->assertMountedActionModalSee('04/03/2026 · Luz de marzo')
            ->callMountedAction()
            ->assertHasFormErrors(['confirmation']);

        // A browser that says nothing is deleted is not believed
        $page->fillForm(['deletes' => false])->callMountedAction();
        $this->assertDatabaseCount('treasury_entries', 1);

        $page->fillForm(['deletes' => true, 'confirmation' => true])->callMountedAction()->assertHasNoFormErrors();
        $this->assertDatabaseCount('treasury_entries', 0);
        $this->assertFalse($line->refresh()->isSettled());
    }

    public function test_undoing_a_match_leaves_the_entry_and_asks_for_no_box(): void
    {
        $entry = $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank);
        [$line] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ']);
        $this->matching()->match($line->id, [$entry->id], null);

        $this->tray()->set('activeTab', 'settled')
            ->mountAction($this->on(StatementMatchActions::UNDO, $line))
            ->assertMountedActionModalSee('Las entradas del libro se quedan como están.')
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id]);
        $this->assertFalse($line->refresh()->isSettled());
    }

    public function test_many_suggestions_are_accepted_at_once(): void
    {
        $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank);
        $lines = $this->bankSays(['260304', -1_250, 'LUZ'], ['260305', -900, 'AGUA']);

        $this->tray()->filterTable('notice', 'suggested')->assertCanSeeTableRecords([$lines[0]])->assertCanNotSeeTableRecords([$lines[1]]);
        $this->tray()->callTableBulkAction(StatementMatchActions::ACCEPT_MANY, $lines);

        $this->assertSame(['1 línea emparejada'], $this->notices());
        $this->assertSame([true, false], [$lines[0]->refresh()->isSettled(), $lines[1]->refresh()->isSettled()]);
    }

    public function test_many_are_written_at_once(): void
    {
        [$one, $other, $in] = $this->bankSays(['260304', -100, 'COMISION'], ['260404', -200, 'COMISION'], ['260405', 100, 'ABONO']);
        $data = ['category_id' => $this->usual('Alquiler del local')];

        $this->tray()->callTableBulkAction(StatementMatchActions::ENTER_MANY, [$one, $in]);
        $this->assertContains('Has marcado cobros y pagos a la vez. Apúntalos por separado.', $this->notices());
        $this->assertDatabaseCount('treasury_entries', 0);

        // What the bank wrote names people: it is only taken when somebody says so
        $this->tray()->callTableBulkAction(StatementMatchActions::ENTER_MANY, [$one, $other], $data)->assertHasFormErrors(['concept' => 'required']);
        $this->tray()->callTableBulkAction(StatementMatchActions::ENTER_MANY, [$one, $other], [...$data, 'concept' => ' '])->assertHasFormErrors(['concept']);
        $this->assertDatabaseCount('treasury_entries', 0);

        $this->tray()->callTableBulkAction(StatementMatchActions::ENTER_MANY, [$one, $other], [...$data, 'use_bank_text' => true])->assertHasNoFormErrors();
        $this->assertSame(['COMISION', 'COMISION'], TreasuryEntryModel::query()->pluck('concept')->all());
    }

    public function test_those_that_may_be_in_the_ledger_are_told_and_left_out(): void
    {
        $this->anEntry(cents: 900, on: '2026-03-06', accountId: $this->bank);
        [$out, $like] = $this->bankSays(['260304', -100, 'COMISION'], ['260305', -900, 'AGUA']);

        $this->tray()->selectTableRecords([$out->id, $like->id])
            ->mountAction(TestAction::make(StatementMatchActions::ENTER_MANY)->table()->bulk())
            ->assertMountedActionModalSee('1 de ellas puede estar ya en el libro y se queda como está.')
            ->fillForm(['category_id' => $this->usual('Alquiler del local'), 'concept' => 'Gastos'])
            ->callMountedAction()
            ->assertHasNoFormErrors();
        $this->assertSame(['1 entrada apuntada'], $this->notices());
        $this->assertSame([true, false], [$out->refresh()->isSettled(), $like->refresh()->isSettled()]);
    }

    public function test_a_match_that_adds_up_no_more_is_told_and_undone(): void
    {
        $entry = $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank, concept: 'Luz de marzo');
        [$line] = $this->bankSays(['260306', -1_250, 'RECIBO LUZ']);
        $this->matching()->match($line->id, [$entry->id], null);
        // As its source does with one that comes from another module
        TreasuryEntryModel::query()->whereKey($entry->id)->update(['amount_cents' => 1_000, 'effect_cents' => -1_000]);

        $this->get(TreasuryEntryResource::getUrl('view', ['record' => $entry->id]))->assertOk()->assertDontSee('Casa con el banco');
        Livewire::test(ListTreasuryEntries::class)->filterTable('notice', 'no_bank_line')->assertCanSeeTableRecords(TreasuryEntryModel::query()->get());

        $this->tray()->assertSee('ya no suma lo mismo')
            ->mountAction($this->on(StatementMatchActions::ENTER, $line))
            ->assertMountedActionModalSee(['Esta línea ya tenía emparejado algo que ha cambiado', 'Luz de marzo']);
        $this->tray()->mountAction($this->on(StatementMatchActions::MATCH, $line))->assertSchemaStateSet(['entries' => [$entry->id]]);
        $this->tray()->assertActionVisible($this->on(StatementMatchActions::UNDO, $line))
            ->callAction($this->on(StatementMatchActions::UNDO, $line))
            ->assertHasNoFormErrors();
        $this->assertDatabaseCount('treasury_statement_matches', 0);
        $this->tray()->assertActionHidden($this->on(StatementMatchActions::UNDO, $line));
    }

    public function test_one_dealt_with_meanwhile_is_told(): void
    {
        [$line] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ']);
        $data = new StatementEntryDTO(EntryKind::Expense, 'Luz', $this->usual('Alquiler del local'));
        $page = $this->tray()->mountAction($this->on(StatementMatchActions::ENTER, $line))
            ->fillForm(['category_id' => $data->categoryId, 'concept' => 'Luz']);
        $this->matching()->enter($line->id, $data, null);

        $page->callMountedAction();
        $this->assertSame(['Alguien ha resuelto o descartado ya alguna de estas líneas. Vuelve a mirarla.'], $this->notices());
        $this->assertDatabaseCount('treasury_entries', 1);
    }

    public function test_nothing_is_done_with_a_line_of_a_closed_year(): void
    {
        [$line] = $this->bankSays(['260304', -1_250, 'RECIBO LUZ']);
        $this->travelTo('2027-02-01 10:00:00');
        $this->closed($this->year);

        $this->tray()->assertSee('Su ejercicio está cerrado')
            ->assertActionHidden($this->on(StatementMatchActions::ENTER, $line))
            ->assertActionHidden($this->on(StatementMatchActions::MATCH, $line));
    }

    public function test_the_ledger_says_what_goes_with_the_bank_and_never_its_text(): void
    {
        $byHand = $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank);
        $alone = $this->anEntry(cents: 777, on: '2026-03-05', accountId: $this->bank);
        $later = $this->anEntry(cents: 778, on: '2026-05-05', accountId: $this->bank);
        [$matched, $entered] = $this->bankSays(['260306', -1_250, 'A ANA PEREZ'], ['260307', -900, 'AGUA']);
        $this->matching()->match($matched->id, [$byHand->id], null);
        $written = $this->matching()->enter($entered->id, new StatementEntryDTO(EntryKind::Expense, 'Agua', $this->usual('Alquiler del local')), null);
        [$byHand, $alone, $later, $written] = array_map(static fn (string $id): TreasuryEntryModel => TreasuryEntryModel::query()->whereKey($id)->sole(), [$byHand->id, $alone->id, $later->id, $written->id]);

        $ledger = static fn (): Testable => Livewire::test(ListTreasuryEntries::class);
        $ledger()->filterTable('origin', 'statement')->assertCanSeeTableRecords([$written])->assertCanNotSeeTableRecords([$byHand, $alone]);
        $ledger()->filterTable('origin', 'by_hand')->assertCanSeeTableRecords([$byHand, $alone])->assertCanNotSeeTableRecords([$written]);
        $ledger()->filterTable('notice', 'no_bank_line')->assertCanSeeTableRecords([$alone])->assertCanNotSeeTableRecords([$byHand, $written, $later]);

        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $this->get(TreasuryEntryResource::getUrl('view', ['record' => $byHand]))->assertOk()->assertSee('Casa con el banco: Banco, 06/03/2026')->assertDontSee('A ANA PEREZ');
    }

    public function test_the_form_of_one_matched_says_what_does_not_change(): void
    {
        $entry = $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank);
        [$line] = $this->bankSays(['260306', -1_250, 'LUZ']);
        $this->matching()->match($line->id, [$entry->id], null);

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->assertSee('Esta entrada casa con una línea del banco')
            ->fillForm(['amount' => '13'])
            ->call('save');
        $this->assertNotSame([], $this->notices());
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 1_250]);
    }

    public function test_the_balance_of_the_bank_is_compared_and_kept(): void
    {
        $this->tray()->assertActionHidden(StatementBalanceAction::NAME);
        $this->bankSays(['260304', -1_250, 'LUZ']);

        $page = $this->tray()
            ->mountAction(StatementBalanceAction::NAME)
            ->assertMountedActionModalSee(['31/03/2026', '87,50 €', '100,00 €', '1 línea, -12,50 €', 'La diferencia es justo lo que queda por resolver.']);
        $this->anEntry(cents: 1_250, on: '2026-03-04', accountId: $this->bank);
        $page->callMountedAction();
        $this->assertDatabaseCount('treasury_balance_checks', 0);

        $page->callMountedAction()->assertHasNoFormErrors();
        $check = TreasuryBalanceCheckModel::query()->sole();
        $this->assertSame(['2026-03-31', 8_750, 8_750, 'Extracto del 01/03/2026 al 31/03/2026'], [$check->checked_on->format('Y-m-d'), $check->real_cents, $check->book_cents, $check->note]);
    }

    public function test_undoing_an_import_says_what_goes_with_it(): void
    {
        [$line] = $this->bankSays(['260304', -1_250, 'LUZ']);
        $this->matching()->enter($line->id, new StatementEntryDTO(EntryKind::Expense, 'Luz de marzo', $this->usual('Alquiler del local')), null);
        $import = TreasuryStatementImportModel::query()->sole();
        $page = Livewire::test(ManageStatementImports::class)
            ->mountAction(TestAction::make('delete')->table($import))
            ->assertMountedActionModalSee('También se borra 1 entrada del libro que se apuntó desde aquí');

        $this->travelTo('2027-02-01 10:00:00');
        $this->approved($this->year);
        $page->fillForm(['read' => app(StatementImportServiceInterface::class)->undoing($import->id)->fingerprint, 'confirmation' => true])->callMountedAction();
        $this->assertSame(['Tiene líneas de un ejercicio ya aprobado, donde solo se pueden descartar. No se ha deshecho nada.'], $this->notices());
        $this->assertDatabaseCount('treasury_entries', 1);
    }

    public function test_the_page_asks_the_same_whatever_it_shows(): void
    {
        $queries = 0;
        DB::listen(static function () use (&$queries): void {
            $queries++;
        });
        $count = function (int $lines) use (&$queries): int {
            $this->bankSays(...array_map(static fn (int $n): array => [sprintf('2603%02d', $n), -100 * $lines - $n, 'GASTO '.$lines.' '.$n], range(1, $lines)));
            $before = $queries;
            $this->tray();

            return $queries - $before;
        };

        $count(1);
        $this->assertSame($count(2), $count(6));
    }

    /**
     * @param  array{string, int, string}  ...$moves
     * @return list<TreasuryStatementLineModel>
     */
    private function bankSays(array ...$moves): array
    {
        $had = TreasuryStatementLineModel::query()->pluck('id')->all();
        $this->importFile($this->bank, $this->norma43($this->norma43Account(array_values($moves))));

        return array_values(TreasuryStatementLineModel::query()->whereKeyNot($had)->orderBy('position')->get()->all());
    }

    /**
     * @return Testable<ListStatementLines>
     */
    private function tray(): Testable
    {
        return Livewire::test(ListStatementLines::class);
    }

    /**
     * @param  Testable<ListStatementLines>  $page  with the dialog of a line open
     * @return Testable<ListStatementLines>
     */
    private function entering(Testable $page, string $concept): Testable
    {
        return $page->update(
            calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
            updates: ['mountedActions.0.data.category_id' => $this->usual('Suministros'), 'mountedActions.0.data.concept' => $concept],
        )->assertHasNoFormErrors();
    }

    private function on(string $action, TreasuryStatementLineModel $line): TestAction
    {
        return TestAction::make($action)->table($line);
    }

    private function matching(): StatementMatchServiceInterface
    {
        return app(StatementMatchServiceInterface::class);
    }
}
