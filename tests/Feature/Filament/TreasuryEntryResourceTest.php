<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\AccountDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource\Pages\ListTreasuryAccounts;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource\Pages\ListTreasuryCategories;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\CreateTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\MeanwhileWriteLock;
use Modules\Treasury\Tests\Support\ReadsNotices;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Asociación → Tesorería»: the ledger
 */
final class TreasuryEntryResourceTest extends ModuleTestCase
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
        $this->registerOnAdminPanel([TreasuryEntryResource::class, FiscalYearResource::class, TreasuryAccountResource::class, TreasuryCategoryResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->bank = $this->anAccount();
        $this->cash = $this->anAccount('Caja', AccountType::Cash);
        $this->year = $this->firstYear('2025-01-01', $this->opening([$this->bank->id => 100_000, $this->cash->id => 5_000]));
        app(FiscalYearServiceInterface::class)->openNext(null);
    }

    public function test_it_is_the_main_entry_of_the_module(): void
    {
        $this->assertSame(PanelNavigationGroup::Association->getLabel(), TreasuryEntryResource::getNavigationGroup());
        $this->assertSame(50, TreasuryEntryResource::getNavigationSort());
        $this->assertSame('Tesorería', TreasuryEntryResource::getNavigationLabel());
    }

    public function test_every_choice_and_refusal_has_its_text(): void
    {
        foreach (EntryRefusal::cases() as $refusal) {
            $this->assertStringNotContainsString('treasury::', EntryActions::refusal($refusal));
        }
        foreach (['kinds' => EntryKind::cases(), 'movements' => EquityMovement::cases()] as $group => $cases) {
            foreach ($cases as $case) {
                $this->assertNotSame('treasury::messages.entries.'.$group.'.'.$case->value, __('treasury::messages.entries.'.$group.'.'.$case->value));
            }
        }
    }

    public function test_without_a_permission_it_stays_out_of_reach(): void
    {
        $entry = $this->anEntry();
        $this->actingAs($this->userWith());

        $this->assertFalse(TreasuryEntryResource::canViewAny());
        Livewire::test(ListTreasuryEntries::class)->assertForbidden();
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->assertForbidden();
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function onlySee(): array
    {
        return ['seeing' => [TreasuryPermissions::VIEW_ANY], 'closing' => [TreasuryPermissions::CLOSE]];
    }

    #[DataProvider('onlySee')]
    public function test_whoever_does_not_manage_it_only_looks(string $permission): void
    {
        $entry = $this->model($this->anEntry());
        $this->actingAs($this->userWith($permission));

        Livewire::test(ListTreasuryEntries::class)
            ->assertCanSeeTableRecords([$entry])
            ->assertActionHidden('create')
            ->assertActionHidden(TestAction::make('edit')->table($entry))
            ->assertActionHidden(TestAction::make(EntryActions::VOUCHERS)->table($entry))
            ->assertActionHidden(TestAction::make(DeleteAction::class)->table($entry))
            ->assertActionVisible(TestAction::make(ChangeHistory::ENTRY)->table($entry));
        Livewire::test(CreateTreasuryEntry::class)->assertForbidden();
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->assertForbidden();
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->assertOk()->assertActionHidden('edit');
    }

    public function test_an_expense_is_entered_with_its_voucher(): void
    {
        Livewire::test(CreateTreasuryEntry::class)
            ->assertFormSet(['kind' => 'expense', 'occurred_on' => '2026-06-15'])
            ->fillForm([
                'occurred_on' => '2026-06-01', 'amount' => '1.234,56', 'account_id' => $this->bank->id, 'category_id' => $this->usual('Alquiler del local'),
                'concept' => 'Alquiler de junio', 'counterparty' => 'Inmobiliaria',
                'vouchers' => [['url' => 'https://example.com/junio.pdf', 'document_number' => 'J-6', 'issued_on' => '2026-06-01', 'issuer_tax_id' => 'b-12345678']],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect(TreasuryEntryResource::getUrl());

        $entry = TreasuryEntryModel::query()->sole();
        $this->assertSame([-123_456, 'Alquiler de junio', auth()->id()], [$entry->effect_cents, $entry->concept, $entry->created_by]);
        $this->assertDatabaseHas('treasury_vouchers', ['entry_id' => $entry->id, 'url' => 'https://example.com/junio.pdf', 'document_number' => 'J-6', 'issuer_tax_id' => 'B12345678']);
    }

    public function test_each_kind_asks_for_what_it_needs(): void
    {
        $loan = $this->anEquityCategory();
        $page = Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'transfer'])
            ->assertFormFieldVisible('to_account_id')
            ->assertFormFieldHidden('category_id')
            ->assertFormFieldHidden('movement')
            ->fillForm(['amount' => '20', 'concept' => 'A la caja', 'account_id' => $this->bank->id, 'to_account_id' => $this->bank->id])
            ->call('create')
            ->assertHasFormErrors(['to_account_id'])
            ->fillForm(['to_account_id' => $this->cash->id])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_entries', ['kind' => 'transfer', 'effect_cents' => -2_000, 'to_account_id' => $this->cash->id]);

        $page = Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['kind' => 'equity', 'movement' => 'deposit_given'])
            ->assertFormFieldHidden('to_account_id')
            ->fillForm(['amount' => '20', 'concept' => 'Préstamo', 'account_id' => $this->bank->id, 'category_id' => $loan->id])
            ->call('create')
            // A loan is not among the deposits
            ->assertHasFormErrors(['category_id']);
        $page->fillForm(['movement' => 'loan_received'])->fillForm(['category_id' => $loan->id])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('treasury_entries', ['kind' => 'equity', 'movement' => 'loan_received', 'effect_cents' => 2_000]);
    }

    public function test_what_is_not_valid_is_said_beside_its_field(): void
    {
        $valid = ['occurred_on' => '2026-06-01', 'amount' => '10', 'account_id' => $this->bank->id, 'category_id' => $this->usual('Seguros'), 'concept' => 'Seguro'];

        foreach ([
            'amount' => ['0', '-5', 'diez', '1000000'],
            'concept' => ["\u{00A0}", str_repeat('a', 201)],
            'occurred_on' => ['2026-06-16', '2024-12-31'],
            'category_id' => [$this->usual('Donaciones')],
        ] as $field => $values) {
            foreach ($values as $value) {
                Livewire::test(CreateTreasuryEntry::class)->fillForm([...$valid, $field => $value])->call('create')->assertHasFormErrors([$field]);
            }
        }

        foreach (['http://example.com', '/admin', 'javascript:alert(1)', 'example.com'] as $url) {
            Livewire::test(CreateTreasuryEntry::class)->fillForm([...$valid, 'vouchers' => [['url' => $url]]])->call('create')->assertHasFormErrors();
        }

        $this->assertDatabaseCount('treasury_entries', 0);
    }

    public function test_a_prize_above_250_euros_is_told_about_and_not_refused(): void
    {
        // Of a thing it counts what it cost and a fifth more, so 300 € are passed from 250 €
        $notice = 'Un premio en dinero de más de 300 €, o un objeto que costó más de 250 €, puede llevar retención o ingreso a cuenta del IRPF.';
        $page = Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['category_id' => $this->usual('Premios en metálico'), 'amount' => '250', 'account_id' => $this->bank->id, 'concept' => 'Primer premio'])
            ->assertDontSee($notice)
            ->fillForm(['amount' => '250,01'])
            ->assertSee($notice)
            ->call('create')
            ->assertHasNoFormErrors();
        $page->assertHasNoErrors();
        $this->assertDatabaseHas('treasury_entries', ['amount_cents' => 25_001]);

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['category_id' => $this->usual('Seguros'), 'amount' => '900'])
            ->assertDontSee($notice);
    }

    public function test_a_cash_box_left_below_zero_is_told_and_stays_told_in_the_ledger(): void
    {
        $told = 'La caja "Caja" se queda en -10,00 € el 01/06/2026.';

        Livewire::test(CreateTreasuryEntry::class)
            ->fillForm(['occurred_on' => '2026-06-01', 'amount' => '60', 'account_id' => $this->cash->id, 'category_id' => $this->usual('Suministros'), 'concept' => 'Luz'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified($told);
        Livewire::test(ListTreasuryEntries::class)->assertSee($told);

        $this->anEntry(EntryKind::Income, 1_000, '2026-05-01', $this->cash->id);
        Livewire::test(ListTreasuryEntries::class)->assertDontSee('se queda en');
    }

    public function test_the_cash_box_an_entry_leaves_is_told_about_too(): void
    {
        $income = $this->anEntry(EntryKind::Income, 10_000, '2026-02-01', $this->cash->id);
        $this->anEntry(cents: 12_000, on: '2026-02-02', accountId: $this->cash->id);

        Livewire::test(EditTreasuryEntry::class, ['record' => $income->id])
            ->fillForm(['account_id' => $this->bank->id])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('La caja "Caja" se queda en -70,00 € el 02/02/2026.');
    }

    public function test_a_reversal_takes_from_the_totals_of_the_year_it_is_in(): void
    {
        $loan = $this->anEquityCategory();
        $undone = [
            $this->anEntry(cents: 5_000, on: '2025-02-01'),
            $this->anEntry(EntryKind::Income, 2_000, '2025-02-01'),
            $this->anEntry(EntryKind::Transfer, 700, '2025-02-01', toAccountId: $this->cash->id),
            $this->anEntry(EntryKind::Equity, 900, '2025-02-01', categoryId: $loan->id, movement: EquityMovement::LoanReceived),
        ];
        $this->approved($this->year);
        $this->anEntry(cents: 8_000, on: '2026-02-01');

        foreach ($undone as $entry) {
            $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-02-02'), Money::fromCents(500), 'Contraasiento', 'De más'));
        }

        // 80 € less 5 € of expenses, and 5 € less of income; the transfer and the loan add nothing
        Livewire::test(ListTreasuryEntries::class)
            ->assertSee('Ingresos: -5,00 € · Gastos: 75,00 € · Diferencia: -80,00 €.')
            ->filterTable('category_id', $loan->id)
            ->assertSee('Ingresos: 0,00 € · Gastos: 0,00 €')
            ->resetTableFilters()
            ->filterTable('fiscal_year_id', $this->year->id)
            ->assertSee('Ingresos: 20,00 € · Gastos: 50,00 €');
    }

    public function test_the_ledger_is_filtered_and_added_up(): void
    {
        $before = $this->model($this->anEntry(cents: 7_000, on: '2025-02-01', concept: 'Del año pasado'));
        $expense = $this->model($this->anEntry(cents: 2_050, on: '2026-02-01', concept: 'Alquiler'));
        $income = $this->model($this->anEntry(EntryKind::Income, 10_000, '2026-02-02', $this->cash->id, concept: 'Donación'));
        $transfer = $this->model($this->anEntry(EntryKind::Transfer, 500, '2026-02-03', toAccountId: $this->cash->id, concept: 'Ingreso en caja'));

        // The year under way, unless another is chosen
        $page = Livewire::test(ListTreasuryEntries::class)
            ->assertCanSeeTableRecords([$transfer, $income, $expense], inOrder: true)
            ->assertCanNotSeeTableRecords([$before])
            ->assertSee('Ingresos: 100,00 € · Gastos: 20,50 € · Diferencia: 79,50 €.')
            ->assertSee(['+100,00 €', '-20,50 €', 'Banco → Caja']);

        $page->filterTable('account', $this->cash->id)->assertCanSeeTableRecords([$income, $transfer])->assertCanNotSeeTableRecords([$expense])
            ->assertSee('Gastos: 0,00 €');
        $page->resetTableFilters()->filterTable('category_id', $this->usual('Alquiler del local'))->assertCanSeeTableRecords([$expense])->assertCanNotSeeTableRecords([$income, $transfer]);
        $page->resetTableFilters()->filterTable('fiscal_year_id', $this->year->id)->assertCanSeeTableRecords([$before])->assertCanNotSeeTableRecords([$expense]);
        $page->resetTableFilters()->searchTable('donac')->assertCanSeeTableRecords([$income])->assertCanNotSeeTableRecords([$expense])
            ->assertSee('Ingresos: 100,00 € · Gastos: 0,00 €');
    }

    public function test_the_notices_find_what_is_to_be_looked_at(): void
    {
        $prize = $this->model($this->anEntry(cents: 25_001, on: '2026-02-01', categoryId: $this->usual('Premios en metálico')));
        $small = $this->model($this->anEntry(cents: 25_000, on: '2026-02-01', categoryId: $this->usual('Premios en metálico')));
        $rent = $this->model($this->anEntry(cents: 90_000, on: '2026-02-01'));

        $page = Livewire::test(ListTreasuryEntries::class)->filterTable('notice', 'big_prize')->assertCanSeeTableRecords([$prize])->assertCanNotSeeTableRecords([$small, $rent]);
        $page->filterTable('notice', 'unclassified')->assertCanNotSeeTableRecords([$prize, $small, $rent]);

        $pile = $this->anAccount('Por clasificar');
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], $pile->id));
        $unclassified = $this->model($this->anEntry(on: '2026-02-01', accountId: $pile->id));
        Livewire::test(ListTreasuryEntries::class)->filterTable('notice', 'unclassified')->assertCanSeeTableRecords([$unclassified])->assertCanNotSeeTableRecords([$prize]);
    }

    public function test_an_entry_shows_its_vouchers_as_links_out_of_the_site(): void
    {
        $entry = $this->anEntry(on: '2026-02-01', concept: 'Imprenta', vouchers: [new Voucher(null, 'https://example.com/a.pdf?x=1&y=2', 'F-1', new DateTimeImmutable('2026-01-31'), 'B12345678')]);

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->assertSee(['Imprenta', '-10,00 €', 'Fuera de la web', 'F-1', '31/01/2026', 'B12345678'])
            ->assertSeeHtml('<a href="https://example.com/a.pdf?x=1&amp;y=2" target="_blank" rel="noopener noreferrer nofollow"');
        $this->assertSame(TreasuryEntryResource::getUrl('view', ['record' => $entry->id]), TreasuryEntryResource::getGlobalSearchResultUrl($this->model($entry)));
        $this->assertContains('Imprenta', TreasuryEntryResource::getGlobalSearchResults('impren')->map(static fn ($result): string => (string) $result->title)->all());
    }

    public function test_one_is_changed_and_its_history_says_so(): void
    {
        $entry = $this->anEntry(on: '2026-02-01');

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])
            ->assertFormSet(['amount' => '10,00', 'concept' => 'Un apunte', 'occurred_on' => '2026-02-01'])
            ->fillForm(['amount' => '12,5', 'occurred_on' => '2025-12-30'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 1_250, 'fiscal_year_id' => $this->year->id]);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(ChangeHistory::ENTRY)
            ->assertMountedActionModalSee(['Entrada modificada', 'Importe: 10,00 € → 12,50 €', 'Fecha: 01/02/2026 → 30/12/2025', 'Entrada apuntada']);
    }

    public function test_the_history_tells_long_texts_whole(): void
    {
        $url = 'https://example.com/'.str_repeat('carpeta/', 30).'final.pdf';
        $notes = str_repeat('Una nota muy larga. ', 20);
        $entry = $this->anEntry(on: '2026-02-01', vouchers: [new Voucher(null, $url)]);
        $this->editEntry($entry->id, $this->entryData(on: '2026-02-01', notes: $notes.'Principio.'));
        $this->editEntry($entry->id, $this->entryData(on: '2026-02-01', notes: $notes.'Desenlace.'));
        $vouchers = app(VoucherServiceInterface::class);
        $vouchers->save($entry->id, new VoucherList, $vouchers->of($entry->id)->fingerprint(), null);

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(ChangeHistory::ENTRY)
            ->assertMountedActionModalSee(['Antes', 'Después', $notes.'Principio.', $notes.'Desenlace.', $url])
            // Folded, it tells where they start to differ
            ->assertMountedActionModalSee('Notas: …rga. Una nota muy larga. Principio. → …rga. Una nota muy larga. Desenlace.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function barelyCut(): array
    {
        return [
            // Short enough to be told whole, had both not started the same for so long
            'cut at the start' => [str_repeat('Material de la sala. ', 5)],
            // Few characters, and wider than they are many
            'cut at the end' => [str_repeat('🎲', 70)],
        ];
    }

    #[DataProvider('barelyCut')]
    public function test_whatever_the_history_cuts_can_be_read_whole(string $start): void
    {
        $entry = $this->anEntry(on: '2026-02-01', concept: $start.'Uno');
        $this->editEntry($entry->id, $this->entryData(on: '2026-02-01', concept: $start.'Dos'));

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(ChangeHistory::ENTRY)
            ->assertMountedActionModalSee(['Antes', $start.'Uno', 'Después', $start.'Dos']);
    }

    public function test_whoever_deletes_one_is_not_told_that_somebody_did(): void
    {
        foreach ([ViewTreasuryEntry::class, EditTreasuryEntry::class] as $page) {
            $entry = $this->anEntry(on: '2026-02-01');

            Livewire::test($page, ['record' => $entry->id])
                ->callAction(DeleteAction::class, ['confirmation' => true])
                ->assertRedirect(TreasuryEntryResource::getUrl());
            $this->assertSame([__('filament-actions::delete.single.notifications.deleted.title')], $this->notices());
            $this->assertDatabaseMissing('treasury_entries', ['id' => $entry->id]);
        }
    }

    public function test_a_deleted_reversal_reads_as_what_it_was(): void
    {
        $entry = $this->anEntry(cents: 5_000, on: '2025-02-01', concept: 'Imprenta');
        $this->approved($this->year);
        $reversal = $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-02-02'), Money::fromCents(500), 'Devuelto', 'De más'));
        $this->deleteEntry($reversal->id);

        Livewire::test(ListTreasuryEntries::class)
            ->mountAction(ChangeHistory::DELETED_ENTRIES)
            ->assertMountedActionModalSee(['Contraasiento borrado', 'Fecha de la entrada que deshacía: 01/02/2025 → nada', 'Concepto de la entrada que deshacía: Imprenta → nada'])
            ->assertMountedActionModalDontSee('Entrada borrada');
    }

    /**
     * @return array<string, array{int}>
     */
    public static function meanwhileUndone(): array
    {
        return ['in part' => [1_000], 'whole' => [5_000]];
    }

    #[DataProvider('meanwhileUndone')]
    public function test_a_reversal_entered_with_the_dialog_open_is_told(int $cents): void
    {
        $entry = $this->anEntry(cents: 5_000, on: '2025-02-01');
        $this->approved($this->year);
        $page = Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(EntryActions::REVERSE)->fillForm(['amount' => '10', 'notes' => 'De más']);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-02-02'), Money::fromCents($cents), 'Contraasiento', 'De más'));

        $page->call('callMountedAction')->assertNotified('Alguien ha apuntado, cambiado o borrado otro contraasiento de esta entrada mientras tenías el diálogo abierto, y no se ha guardado nada. Vuelve a abrirlo para ver lo que queda.');
        $this->assertDatabaseCount('treasury_entries', 2);
    }

    /**
     * As the browser does, with what was written last in the same request as the button: the page is
     * asked for its reversals before this one is entered
     */
    public function test_the_page_of_an_entry_shows_what_undoes_it_once_entered(): void
    {
        $entry = $this->anEntry(cents: 5_000, on: '2025-02-01');
        $this->approved($this->year);

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(EntryActions::REVERSE)
            ->update(
                calls: [['method' => 'callMountedAction', 'params' => [], 'path' => '']],
                updates: ['mountedActions.0.data.amount' => '10', 'mountedActions.0.data.concept' => 'Era menos', 'mountedActions.0.data.notes' => 'De más'],
            )
            ->assertHasNoFormErrors()
            ->assertSee('Era menos');
    }

    public function test_a_page_left_open_undoes_nothing_and_says_when_the_year_was_closed(): void
    {
        $entry = $this->anEntry(on: '2025-02-01');
        $stale = Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->fillForm(['amount' => '1']);
        $this->editEntry($entry->id, $this->entryData(cents: 2_000, on: '2025-02-01'));
        $stale->call('save')->assertNotified('Alguien ha cambiado la entrada mientras tenías la página abierta y no se ha guardado nada. Recárgala para ver cómo está.');

        $open = Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->fillForm(['amount' => '1']);
        $this->closed($this->year);
        $open->call('save')->assertHasFormErrors(['occurred_on']);

        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 2_000]);
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->assertForbidden();
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->assertActionHidden('edit')
            ->assertActionHidden('delete')
            ->assertActionHidden(EntryActions::REVERSE)
            ->assertActionVisible(EntryActions::VOUCHERS);
    }

    public function test_one_is_deleted_with_the_box_ticked_and_leaves_its_trace(): void
    {
        $entry = $this->model($this->anEntry(on: '2026-02-01', concept: 'Repetida'));

        Livewire::test(ListTreasuryEntries::class)
            ->assertActionHidden(ChangeHistory::DELETED_ENTRIES)
            ->callAction(TestAction::make(DeleteAction::class)->table($entry), ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id]);

        Livewire::test(ListTreasuryEntries::class)->callAction(TestAction::make(DeleteAction::class)->table($entry), ['confirmation' => true]);
        $this->assertDatabaseMissing('treasury_entries', ['id' => $entry->id]);
        Livewire::test(ListTreasuryEntries::class)
            ->mountAction(ChangeHistory::DELETED_ENTRIES)
            ->assertMountedActionModalSee(['Entrada borrada', 'Concepto: Repetida → nada', 'Importe: 10,00 € → nada']);
    }

    public function test_vouchers_are_changed_in_an_approved_year(): void
    {
        $entry = $this->anEntry(on: '2025-02-01');
        $this->approved($this->year);

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->callAction(EntryActions::VOUCHERS, ['vouchers' => [['url' => 'https://example.com/tarde.pdf']]])
            ->assertHasNoFormErrors()
            ->assertNotified('Justificantes guardados');
        $this->assertDatabaseHas('treasury_vouchers', ['entry_id' => $entry->id, 'url' => 'https://example.com/tarde.pdf']);

        $page = Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(EntryActions::VOUCHERS);
        $vouchers = app(VoucherServiceInterface::class);
        $vouchers->save($entry->id, new VoucherList, $vouchers->of($entry->id)->fingerprint(), null);
        $page->callMountedAction()->assertNotified('Alguien ha cambiado los justificantes mientras los tenías abiertos y no se ha guardado nada. Vuelve a abrirlos para ver cómo están.');
        $this->assertDatabaseCount('treasury_vouchers', 0);
    }

    public function test_an_entry_of_an_approved_year_is_only_reversed(): void
    {
        $entry = $this->anEntry(cents: 5_000, on: '2025-02-01', concept: 'Imprenta');
        $this->approved($this->year);

        $page = Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->assertActionHidden('edit')
            ->assertActionHidden('delete')
            ->callAction(EntryActions::REVERSE, ['notes' => ''])
            ->assertHasFormErrors(['notes']);
        $page->fillForm(['amount' => '60', 'notes' => 'De más'])->callMountedAction()->assertNotified('Los contraasientos no pueden sumar más que la entrada que deshacen.');
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->callAction(EntryActions::REVERSE, ['amount' => '10', 'notes' => 'Era menos'])
            ->assertHasNoFormErrors()
            ->assertNotified('Contraasiento apuntado');

        $reversal = TreasuryEntryModel::query()->whereNotNull('reverses_entry_id')->sole();
        $this->assertSame([1_000, 'Contraasiento de: Imprenta', 'Era menos', '2026-06-15'], [$reversal->effect_cents, $reversal->concept, $reversal->notes, $reversal->occurred_on->format('Y-m-d')]);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->assertSee('Contraasiento de: Imprenta · +10,00 €');
        Livewire::test(ViewTreasuryEntry::class, ['record' => $reversal->id])->assertSee('01/02/2025 · Imprenta · -50,00 €')->assertActionHidden(EntryActions::REVERSE);

        Livewire::test(EditTreasuryEntry::class, ['record' => $reversal->id])
            ->assertFormFieldDisabled('account_id')
            ->assertFormFieldDisabled('category_id')
            ->fillForm(['amount' => '20'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(2_000, $reversal->refresh()->effect_cents);

        // Undone whole: its page and its row say so
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2026-06-15'), Money::fromCents(3_000), 'El resto', 'Era menos'));
        $told = EntryActions::refusal(EntryRefusal::NothingLeft);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(EntryActions::REVERSE)->assertNotified($told)->assertActionNotMounted(EntryActions::REVERSE);
        Livewire::test(ListTreasuryEntries::class)
            ->filterTable('fiscal_year_id', $this->year->id)
            ->mountAction(TestAction::make(EntryActions::REVERSE)->table($this->model($entry)))
            ->assertNotified($told);
    }

    public function test_what_was_switched_off_is_kept_and_not_offered(): void
    {
        $entry = $this->anEntry(on: '2026-02-01', accountId: $this->cash->id);
        $this->editAccount($this->cash->id, new AccountDataDTO('Caja', AccountType::Cash, isActive: false));

        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->fillForm(['concept' => 'Otro'])->call('save')->assertHasNoFormErrors();
        Livewire::test(CreateTreasuryEntry::class)
            // The only one left is already chosen
            ->assertFormSet(['account_id' => $this->bank->id])
            ->fillForm(['amount' => '1', 'concept' => 'Uno', 'category_id' => $this->usual('Seguros'), 'account_id' => $this->cash->id])
            ->call('create')
            ->assertHasFormErrors(['account_id']);
    }

    public function test_the_catalogues_show_what_there_is(): void
    {
        $loan = $this->anEquityCategory();
        $this->anEntry(EntryKind::Equity, 12_300, '2026-02-01', categoryId: $loan->id, movement: EquityMovement::LoanReceived);

        Livewire::test(ListTreasuryAccounts::class)->assertSee(['1.123,00 €', '50,00 €']);
        Livewire::test(ListTreasuryCategories::class)->searchTable('Préstamo')->assertSee('123,00 €');
    }

    public function test_whoever_stops_managing_with_a_page_open_changes_nothing(): void
    {
        $entry = $this->anEntry(on: '2026-02-01');
        $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
        $this->actingAs($user);
        $create = Livewire::test(CreateTreasuryEntry::class)->fillForm(['amount' => '1', 'concept' => 'Uno']);
        $edit = Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->fillForm(['amount' => '1']);
        $vouchers = Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(EntryActions::VOUCHERS)->fillForm(['vouchers' => [['url' => 'https://example.com']]]);

        $this->stopManaging($user);
        $this->assertTrue(TreasuryEntryResource::canViewAny());

        $create->call('create')->assertForbidden();
        $edit->call('save')->assertForbidden();
        $vouchers->call('callMountedAction');
        $this->assertDatabaseCount('treasury_entries', 1);
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 1_000]);
        $this->assertDatabaseCount('treasury_vouchers', 0);
    }

    public function test_whoever_stops_managing_with_a_dialog_open_deletes_and_reverses_nothing(): void
    {
        $approved = $this->anEntry(on: '2025-02-01');
        $this->approved($this->year);
        $entry = $this->model($this->anEntry(on: '2026-02-01'));
        $row = TestAction::make(DeleteAction::class)->table($entry);
        $list = static fn () => Livewire::test(ListTreasuryEntries::class);
        $reversed = static fn () => Livewire::test(ViewTreasuryEntry::class, ['record' => $approved->id]);

        foreach ([
            [$list, $row, ['confirmation' => true]],
            [static fn () => Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id]), DeleteAction::class, ['confirmation' => true]],
            [static fn () => Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id]), DeleteAction::class, ['confirmation' => true]],
            [$reversed, EntryActions::REVERSE, ['notes' => 'De más']],
        ] as [$open, $action, $data]) {
            $user = $this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::VIEW_ANY);
            $this->actingAs($user);
            $page = $open()->mountAction($action)->fillForm($data);

            $this->stopManaging($user);
            $this->assertTrue(TreasuryEntryResource::canViewAny());

            // What the browser sends when the dialog is confirmed
            $page->call('callMountedAction');
            $this->assertDatabaseCount('treasury_entries', 2);
        }

        // The same dialogs, by somebody who still manages them
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $reversed()->mountAction(EntryActions::REVERSE)->fillForm(['notes' => 'De más'])->call('callMountedAction');
        $this->assertDatabaseCount('treasury_entries', 3);
        $list()->mountAction($row)->fillForm(['confirmation' => true])->call('callMountedAction');
        $this->assertDatabaseMissing('treasury_entries', ['id' => $entry->id]);
    }

    public function test_the_histories_are_not_read_once_the_permission_is_gone(): void
    {
        $entry = $this->anEntry(on: '2026-02-01');
        $this->deleteEntry($this->anEntry(on: '2026-02-02')->id);
        $user = $this->userWith(TreasuryPermissions::MANAGE);
        $this->actingAs($user);
        $list = Livewire::test(ListTreasuryEntries::class)->assertActionVisible(ChangeHistory::DELETED_ENTRIES);
        $view = Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->assertActionVisible(ChangeHistory::ENTRY);

        $this->stopManaging($user);

        $list->call('mountAction', ChangeHistory::DELETED_ENTRIES)->assertForbidden();
        $view->call('mountAction', ChangeHistory::ENTRY)->assertForbidden();
    }

    public function test_one_deleted_while_its_change_waits_is_told(): void
    {
        $entry = $this->anEntry(on: '2026-02-01');
        $page = Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->fillForm(['amount' => '1']);
        $this->app->instance(TreasuryWriteLock::class, new MeanwhileWriteLock(static function () use ($entry): void {
            TreasuryEntryModel::query()->whereKey($entry->id)->delete();
        }));

        $page->call('save')->assertNotified('La entrada ya no existe: alguien la ha borrado.');
    }

    public function test_one_deleted_while_its_page_was_open_is_told_and_leads_to_the_ledger(): void
    {
        $gone = 'La entrada ya no existe: alguien la ha borrado.';
        $pages = [
            'saving' => [EditTreasuryEntry::class, static fn ($page) => $page->fillForm(['amount' => '1']), static fn ($page) => $page->call('save')],
            'typing' => [EditTreasuryEntry::class, static fn ($page) => $page, static fn ($page) => $page->set('data.amount', '2')],
            'vouchers' => [ViewTreasuryEntry::class, static fn ($page) => $page->mountAction(EntryActions::VOUCHERS), static fn ($page) => $page->call('callMountedAction')],
        ];

        foreach ($pages as [$class, $before, $after]) {
            $entry = $this->anEntry(on: '2026-02-01');
            $page = $before(Livewire::test($class, ['record' => $entry->id]));
            $this->deleteEntry($entry->id);

            $after($page)->assertRedirect(TreasuryEntryResource::getUrl());
            Notification::assertNotified($gone);
        }

        // One that was never there is still not found
        Livewire::test(EditTreasuryEntry::class, ['record' => '019b0000-0000-7000-8000-000000000000'])->assertNotFound();
    }

    public function test_one_deleted_with_the_dialog_of_its_row_open_is_told(): void
    {
        $entry = $this->model($this->anEntry(on: '2026-02-01'));
        $page = Livewire::test(ListTreasuryEntries::class)->mountAction(TestAction::make(EntryActions::VOUCHERS)->table($entry));
        $this->deleteEntry($entry->id);

        $page->call('callMountedAction')->assertNotified('La entrada ya no existe: alguien la ha borrado.');
    }

    /**
     * @param  array<string, mixed>  $meanwhile
     */
    #[TestWith(['fiscal_year_id', ['occurred_on' => '2025-02-01']])]
    #[TestWith(['account', ['account_id' => 'cash']])]
    #[TestWith(['category_id', ['category_id' => 'Seguros']])]
    #[TestWith(['activity_id', ['activity_id' => null]])]
    #[TestWith(['notice', ['account_id' => 'cash']])]
    public function test_the_dialog_of_a_row_stays_when_a_change_takes_it_out_of_the_filter(string $filter, array $meanwhile): void
    {
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], $this->bank->id));
        $rent = $this->usual('Alquiler del local');
        $activity = $this->anActivity();
        $entry = $this->model($this->anEntry(on: '2026-02-01', accountId: $this->bank->id, categoryId: $rent, activityId: $activity->id));
        $value = ['fiscal_year_id' => $entry->fiscal_year_id, 'account' => $this->bank->id, 'category_id' => $rent, 'activity_id' => $activity->id, 'notice' => 'unclassified'][$filter];
        $page = Livewire::test(ListTreasuryEntries::class)->filterTable($filter, $value)->assertCanSeeTableRecords([$entry])->mountAction(TestAction::make(EntryActions::VOUCHERS)->table($entry));

        $this->editEntry($entry->id, $this->entryData(
            on: $meanwhile['occurred_on'] ?? '2026-02-01',
            accountId: isset($meanwhile['account_id']) ? $this->cash->id : $this->bank->id,
            categoryId: isset($meanwhile['category_id']) ? $this->usual('Seguros') : $rent,
            activityId: array_key_exists('activity_id', $meanwhile) ? null : $activity->id,
        ));

        $page->fillForm(['vouchers' => [['url' => 'https://example.com/uno.pdf']]])->callMountedAction()->assertNotified('Justificantes guardados');
        $page->assertCanNotSeeTableRecords([$entry]);
        $this->assertDatabaseHas('treasury_vouchers', ['entry_id' => $entry->id]);
    }

    public function test_one_row_that_makes_no_sense_does_not_take_the_ledger_down(): void
    {
        $entry = $this->model($this->anEntry(on: '2025-02-01'));
        $this->approved($this->year);
        // Written around the module: an expense in no category
        TreasuryEntryModel::query()->whereKey($entry->id)->update(['category_id' => null]);

        Livewire::test(ListTreasuryEntries::class)
            ->filterTable('fiscal_year_id', $this->year->id)
            ->assertCanSeeTableRecords([$entry->refresh()]);
    }

    public function test_a_longer_ledger_of_an_approved_year_asks_the_database_no_more(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListTreasuryEntries::class)->filterTable('fiscal_year_id', $this->year->id)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $first = $this->anEntry(on: '2025-02-01', activityId: $this->anActivity('Una')->id);
        foreach (range(1, 4) as $day) {
            $this->anEntry(on: '2025-03-0'.$day, activityId: $this->anActivity('Otra '.$day)->id);
        }
        $this->approved($this->year);
        $queries();
        $longer = $queries();
        TreasuryEntryModel::query()->whereKeyNot($first->id)->delete();

        $this->assertSame($queries(), $longer);
    }

    public function test_a_read_only_impersonation_reads_the_history_and_changes_nothing(): void
    {
        $approved = $this->anEntry(on: '2025-02-01');
        $this->approved($this->year);
        $entry = $this->model($this->anEntry(on: '2026-02-01'));
        $actor = $this->userWith(TreasuryPermissions::MANAGE);
        $actor->forceFill(['name' => 'Marta Ejemplo', 'display_name' => 'Marta'])->save();
        $this->actingAs($actor);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $actor, ImpersonationMode::ReadOnly, 'log-id');
        $refused = __('filament.impersonation_read_only.refused', ['name' => 'Marta']);

        Livewire::test(CreateTreasuryEntry::class)->fillForm(['amount' => '1', 'concept' => 'Uno'])->call('create')->assertNotified($refused);
        Livewire::test(EditTreasuryEntry::class, ['record' => $entry->id])->fillForm(['amount' => '1'])->call('save')->assertNotified($refused);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->callAction(EntryActions::VOUCHERS, ['vouchers' => [['url' => 'https://example.com']]])->assertNotified($refused);
        Livewire::test(ListTreasuryEntries::class)->callAction(TestAction::make(DeleteAction::class)->table($entry), ['confirmation' => true])->assertNotified($refused);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $approved->id])->callAction(EntryActions::REVERSE, ['notes' => 'De más'])->assertNotified($refused);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->mountAction(ChangeHistory::ENTRY)->assertMountedActionModalSee('Entrada apuntada');

        $this->assertDatabaseCount('treasury_entries', 2);
        $this->assertDatabaseHas('treasury_entries', ['id' => $entry->id, 'amount_cents' => 1_000]);
        $this->assertDatabaseCount('treasury_vouchers', 0);
    }

    public function test_without_an_open_year_there_is_nowhere_to_enter_anything(): void
    {
        $entry = $this->anEntry(on: '2025-02-01');
        $this->approved($this->year);
        $second = app(FiscalYearRepositoryInterface::class)->last();
        $this->assertInstanceOf(FiscalYear::class, $second);
        $this->approved($second);

        Livewire::test(ListTreasuryEntries::class)->assertActionHidden('create');
        Livewire::test(CreateTreasuryEntry::class)->assertForbidden();
        // Nor anywhere to undo one of an approved year
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->mountAction(EntryActions::REVERSE)
            ->assertNotified(EntryActions::refusal(EntryRefusal::NoFiscalYear))
            ->assertActionNotMounted(EntryActions::REVERSE);
    }

    private function model(Entry $entry): TreasuryEntryModel
    {
        return TreasuryEntryModel::query()->findOrFail($entry->id);
    }
}
