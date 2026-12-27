<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use Illuminate\Contracts\View\View;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\RecordRetentionInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryCategoryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * Until when the suppliers and vouchers of a year are kept, and an entry whose own went
 */
final class RecordRetentionPanelTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    private Entry $entry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, FiscalYearResource::class, TreasuryAccountResource::class, TreasuryCategoryResource::class, TreasuryBudgetResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class, TreasuryStatementLineResource::class]);
        $this->keptFor(FakeRetentionPolicy::defaults());
        $this->year = $this->firstYear();
        $this->entry = app(EntryServiceInterface::class)->create($this->entryData(counterparty: 'Imprenta Ruiz', notes: 'Carteles'), new VoucherList([new Voucher(null, 'https://example.org/1'), new Voucher(null, 'https://example.org/2')]), null);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY, TreasuryPermissions::MANAGE));
    }

    public function test_a_year_says_until_when_it_keeps_them_once_it_is_approved(): void
    {
        $this->closingPage()->assertDontSee('Proveedores y justificantes');

        $this->approvedInMarch();
        $this->closingPage()->assertSee('Los proveedores, las notas y los justificantes de este ejercicio se guardan hasta el 01/03/2037.');

        $this->travelTo('2037-03-02 10:00:00');
        $this->closingPage()->assertSee('acabó el 01/03/2037. 1 entrada los conserva');
    }

    public function test_a_year_does_not_say_that_it_keeps_what_went(): void
    {
        $this->approvedInMarch();
        $this->travelTo('2037-03-02 10:00:00');
        app(RecordRetentionInterface::class)->forgetOld();
        $policies = [
            FakeRetentionPolicy::defaults(),
            FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 6),
            FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 15),
            FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountingRecords),
            FakeRetentionPolicy::failing(),
        ];

        foreach ($policies as $policy) {
            $this->keptFor($policy);
            $this->closingPage()->assertSee('se borraron al acabar su plazo. Los últimos, el 02/03/2037.')->assertDontSee('se guardan')->assertDontSee('Se guardan')->assertDontSee('acabó el');
        }
    }

    public function test_a_year_that_keeps_only_some_says_both(): void
    {
        $loan = $this->anEquityCategory();
        app(EntryServiceInterface::class)->create($this->entryData(EntryKind::Equity, 5_000, '2026-02-01', categoryId: $loan->id, movement: EquityMovement::LoanReceived, counterparty: 'Ana Pérez'), new VoucherList, null);
        // It has nothing to keep nor to lose
        $this->anEntry(EntryKind::Transfer, toAccountId: $this->anAccount('Caja')->id);
        $this->approvedInMarch();
        $this->travelTo('2037-03-02 10:00:00');
        app(RecordRetentionInterface::class)->forgetOld();

        $this->closingPage()->assertSee('justificantes de 1 entrada ya se borraron al acabar su plazo. 1 entrada los conserva: espera a una subvención o un préstamo');
        $this->keptFor(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::AccountingRecords, 15));
        $this->closingPage()->assertSee('ya se borraron al acabar su plazo. Los demás se guardan hasta el 01/03/2042, o más');
        $this->keptFor(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountingRecords));
        $this->closingPage()->assertSee('ya se borraron al acabar su plazo. Los demás se guardan sin fecha de fin');
        $this->keptFor(FakeRetentionPolicy::failing());
        $this->closingPage()->assertSee('ya se borraron al acabar su plazo. De los demás no se puede leer ahora');
    }

    public function test_a_year_that_lost_nothing_says_why_there_is_no_day(): void
    {
        $this->approvedInMarch();
        $this->keptFor(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::AccountingRecords));
        $this->closingPage()->assertSee('Se guardan sin fecha de fin, porque su plazo está desactivado en Privacidad.');

        $this->keptFor(FakeRetentionPolicy::failing());
        $this->closingPage()->assertSee('Ahora no se puede leer hasta cuándo se guardan. Mientras tanto no se borra nada.');
    }

    public function test_an_entry_says_that_its_own_went_and_takes_no_more_vouchers(): void
    {
        $this->entryPage()
            ->assertSee('Imprenta Ruiz')
            ->assertDontSee('al acabar su plazo')
            ->assertActionVisible(EntryActions::VOUCHERS);

        $this->approvedInMarch();
        $this->travelTo('2037-03-02 10:00:00');
        app(RecordRetentionInterface::class)->forgetOld();

        $this->entryPage()
            ->assertDontSee('Imprenta Ruiz')
            ->assertSee('se borraron el 02/03/2037, al acabar su plazo. Tenía 2 justificantes.')
            ->assertSee('Ya no admite justificantes.')
            ->assertActionHidden(EntryActions::VOUCHERS);
    }

    public function test_one_with_nothing_to_delete_does_not_say_that_something_went(): void
    {
        $transfer = $this->anEntry(EntryKind::Transfer, toAccountId: $this->anAccount('Caja')->id);
        $this->approvedInMarch();
        $this->travelTo('2037-03-02 10:00:00');
        app(RecordRetentionInterface::class)->forgetOld();

        Livewire::test(ViewTreasuryEntry::class, ['record' => $transfer->id])
            ->assertSee('acabó el 02/03/2037. Ese día no tenía proveedor o pagador, notas ni justificantes.')
            ->assertDontSee('borraron')
            ->assertActionHidden(EntryActions::VOUCHERS);
    }

    public function test_its_history_says_it_too(): void
    {
        $this->editEntry($this->entry->id, $this->entryData(cents: 2_000, counterparty: 'Imprenta Gil', notes: 'Carteles'));
        $this->approvedInMarch();
        $this->travelTo('2037-03-02 10:00:00');
        app(RecordRetentionInterface::class)->forgetOld();

        $content = $this->entryPage()->instance()->getAction(ChangeHistory::ENTRY)?->record(TreasuryEntryModel::query()->find($this->entry->id))->getModalContent();
        $this->assertInstanceOf(View::class, $content);
        $history = $content->render();

        $this->assertStringContainsString('Proveedor o pagador, notas o justificantes: borrado al acabar su plazo', $history);
        $this->assertStringContainsString('10,00', $history);
        $this->assertStringNotContainsString('Imprenta', $history);
    }

    private function keptFor(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    private function approvedInMarch(): void
    {
        $this->travelTo('2027-03-01 10:00:00');
        $this->approved($this->year);
    }

    /**
     * @return Testable<ViewClosing>
     */
    private function closingPage(): Testable
    {
        return Livewire::test(ViewClosing::class, ['record' => $this->year->id]);
    }

    /**
     * @return Testable<ViewTreasuryEntry>
     */
    private function entryPage(): Testable
    {
        return Livewire::test(ViewTreasuryEntry::class, ['record' => $this->entry->id]);
    }
}
