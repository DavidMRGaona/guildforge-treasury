<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Application\Payments\DTOs\PaymentDTO;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentNotice;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\ChangeAction;
use Modules\Treasury\Domain\Enums\ChangeSubject;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\PaymentRefusal;
use Modules\Treasury\Domain\Enums\WaitReason;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ListFiscalYears;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewFiscalYear;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\EditTreasuryEntry;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ManagePayments;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ViewTreasuryEntry;
use Modules\Treasury\Filament\Support\ChangeHistory;
use Modules\Treasury\Filament\Support\EntryActions;
use Modules\Treasury\Filament\Support\PaymentActions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPaymentModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\PagedPaymentSource;
use Modules\Treasury\Tests\Support\ReadsNotices;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * The payments of other modules in the panel: «Cobros automáticos» and their entries in the ledger
 */
final class PaymentsPanelTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use FollowsPayments;
    use InteractsWithModulePanel;
    use ReadsNotices;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    /** @var array{bank: string, cash: string, unclassified: string} */
    private array $accounts;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, FiscalYearResource::class]);
        InMemoryPaymentSource::install($this->app);
        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->accounts = $this->accountsForPayments();
        $this->year = $this->firstYear('2026-01-01', $this->opening(array_fill_keys($this->accounts, 0)));
    }

    public function test_every_reason_and_refusal_has_its_text(): void
    {
        foreach (PaymentRefusal::cases() as $refusal) {
            $this->assertStringNotContainsString('treasury::', PaymentActions::refusal($refusal));
        }

        foreach (WaitReason::cases() as $reason) {
            foreach (['waits', 'waits_help'] as $group) {
                $this->assertTrue(trans()->has('treasury::messages.payments.'.$group.'.'.$reason->value));
            }
        }

        foreach ([ChangeAction::Entered, ChangeAction::Followed, ChangeAction::ChangeWaits, ChangeAction::Annulled, ChangeAction::TakenOut, ChangeAction::SourceLost, ChangeAction::Kept, ChangeAction::AnnulledByHand, ChangeAction::VouchersDeleted] as $action) {
            $this->assertTrue(trans()->has('treasury::messages.history.actions.entry.'.$action->value));
        }

        foreach (PaymentMethod::cases() as $method) {
            $this->assertTrue(trans()->has('treasury::messages.payments.methods.'.$method->value));
        }
    }

    public function test_what_waits_to_change_what_the_ledger_says_is_told_as_such(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $this->followPayments();
        $ids = array_map(static fn (int $n): string => '0197b1f0-0000-7000-8000-00000000020'.$n, [1, 2, 3]);

        foreach ($ids as $id) {
            $this->paid(3_500, id: $id);
            $this->announce(PaymentNotice::Recorded, $id);
        }

        $this->approved($this->year);
        $this->paid(3_200, id: $ids[0]);
        $this->announce(PaymentNotice::Changed, $ids[0]);
        // The same amount through another account
        $this->paid(3_500, method: PaymentMethod::Cash, id: $ids[1]);
        $this->announce(PaymentNotice::Changed, $ids[1]);
        $this->annulAtItsSource($ids[2]);

        $page = Livewire::test(ManagePayments::class);

        foreach ([
            [$ids[0], '32,00 €', 'Cambio pendiente de un ejercicio abierto', 'En el libro sigue con 35,00 €, en un ejercicio aprobado. El cambio se apunta solo cuando haya otro abierto.'],
            [$ids[1], '35,00 €', 'Cambio pendiente de un ejercicio abierto', 'Ya está en el libro, en un ejercicio aprobado. El cambio se apunta solo cuando haya otro abierto.'],
            [$ids[2], '35,00 €', 'Anulación pendiente de un ejercicio abierto', 'Sigue en el libro, en un ejercicio aprobado. Se deshace sola cuando haya otro abierto.'],
        ] as [$id, $amount, $reason, $help]) {
            $payment = $this->payment($id);
            $page->assertTableColumnStateSet('amount', $amount, $payment)
                ->assertTableColumnStateSet('waits_for', $reason, $payment)
                ->assertTableColumnHasDescription('waits_for', $help, $payment);
        }

        // The three are in the ledger: what is not is their change
        Livewire::test(ListTreasuryEntries::class)
            ->assertSee('3 cobros automáticos con un cambio sin apuntar.')
            ->assertDontSee(['automático sin apuntar', 'automáticos sin apuntar']);

        // The day of this one has not come: neither its entry nor its change are in it
        $this->paid(on: '2027-07-01', id: 'later');
        $this->announce(PaymentNotice::Recorded, 'later');
        Livewire::test(ListTreasuryEntries::class)->assertSee(['1 cobro automático sin apuntar.', '3 cobros automáticos con un cambio sin apuntar.']);
    }

    public function test_undoing_the_migration_leaves_a_reason_the_version_before_reads(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->approved($this->year);
        $this->annulAtItsSource();
        $this->assertSame(['annulment'], TreasuryPaymentModel::query()->pluck('waits_for')->all());

        $migration = require dirname(__DIR__, 3).'/database/migrations/2027_01_03_000001_add_waiting_amount_to_treasury_payments_table.php';
        $migration->down();

        $this->assertSame(['open_year'], TreasuryPaymentModel::query()->pluck('waits_for')->all());
        $migration->up();
    }

    public function test_the_payments_come_in_when_somebody_asks_after_seeing_what_will(): void
    {
        $this->paid();
        $this->paid(2_000, method: PaymentMethod::Cash, id: 'cash');
        $this->paid(on: '2027-01-01', id: 'later');
        $name = PaymentActions::activationOf(InMemoryPaymentSource::TYPE);

        $page = Livewire::test(ManagePayments::class)
            ->assertSee('Sus cobros no se apuntan todavía.')
            ->mountAction($name)
            ->assertMountedActionModalSee(['Ahora se apuntan 2 cobros, por 50,00 €.', 'Banco: 1, por 30,00 €', '1 cobro queda sin apuntar', '01/01/2026'])
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertDatabaseCount('treasury_entries', 0);

        $page->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSee('Comparado con el libro el')
            ->assertSee('Con fecha futura')
            ->assertActionVisible(PaymentActions::REFRESH)
            ->assertActionHidden($name);
        $this->assertCount(2, $this->entered());
        $this->assertDatabaseHas('treasury_payment_sources', ['activated_by' => auth()->id()]);
    }

    public function test_it_warns_of_those_of_years_no_longer_open_and_lets_them_in(): void
    {
        $this->yearsNotOpen();
        $this->paid(1_000, id: 'one');
        $this->paid(2_000, id: 'two');
        $this->paid(4_000, '2027-05-01', id: 'closed');

        Livewire::test(ManagePayments::class)
            ->mountAction(PaymentActions::activationOf(InMemoryPaymentSource::TYPE))
            ->assertMountedActionModalSee([
                '2 cobros de ejercicios aprobados, que suman 30,00 €',
                'Se apuntarán en el ejercicio 2028, con fecha del 01/01/2028.',
                'después hay que hacer un contraasiento de cada uno',
                '1 cobro del ejercicio 2027, cerrado sin aprobar, por 40,00 €',
                'Se apunta en él y sus cuentas dejan de estar al día. Para aprobarlo habrá que reabrirlo y volver a cerrarlo. Si ya está apuntado a mano, reabre antes el ejercicio y bórralo.',
                'salvo los de ejercicios aprobados',
            ])
            ->assertMountedActionModalDontSee('Al menos')
            ->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertCount(3, $this->entered());
    }

    public function test_it_warns_of_none_while_every_year_is_open(): void
    {
        $this->paid();

        Livewire::test(ManagePayments::class)
            ->mountAction(PaymentActions::activationOf(InMemoryPaymentSource::TYPE))
            ->assertMountedActionModalDontSee(['ejercicios aprobados', 'cerrado sin aprobar', 'contraasiento']);
    }

    public function test_with_no_year_open_it_says_when_those_of_the_approved_ones_come_in(): void
    {
        $this->approved($this->year);
        $this->travelTo('2027-06-15 10:00:00');
        $this->paid();

        Livewire::test(ManagePayments::class)
            ->mountAction(PaymentActions::activationOf(InMemoryPaymentSource::TYPE))
            ->assertMountedActionModalSee(['1 cobro de un ejercicio aprobado, por 30,00 €', 'cuando haya un ejercicio abierto, con fecha de su primer día', 'Si ya está apuntado a mano, no se puede borrar']);
    }

    public function test_a_part_counted_never_looks_like_all_of_them(): void
    {
        $this->yearsNotOpen();
        app(PaymentSourceRegistryInterface::class)->register(PagedPaymentSource::class);
        PagedPaymentSource::$payment = new PaymentDTO(self::FEE, 3_000, '2026-03-10', PaymentMethod::Cash, 'Cuota 2026');
        PagedPaymentSource::$neverEnds = true;

        try {
            Livewire::test(ManagePayments::class)
                ->mountAction(PaymentActions::activationOf(PagedPaymentSource::TYPE))
                ->assertMountedActionModalSee([
                    'Al menos 1 cobro de un ejercicio aprobado, por 30,00 € o más',
                    'Entre los que faltan puede haber más de ejercicios aprobados o cerrados.',
                ]);
        } finally {
            PagedPaymentSource::$neverEnds = false;
        }
    }

    public function test_several_of_a_closed_year_are_told_as_several(): void
    {
        $this->yearsNotOpen();
        $this->paid(1_000, '2027-05-01', id: 'one');
        $this->paid(2_000, '2027-06-01', id: 'two');

        Livewire::test(ManagePayments::class)
            ->mountAction(PaymentActions::activationOf(InMemoryPaymentSource::TYPE))
            ->assertMountedActionModalSee([
                '2 cobros del ejercicio 2027, cerrado sin aprobar, que suman 30,00 €',
                'Se apuntan en él y sus cuentas dejan de estar al día.',
                'Si alguno ya está apuntado a mano, reabre antes el ejercicio y bórralo.',
            ]);
    }

    /**
     * None of those counted is of an approved year, and among the rest there may be one
     */
    public function test_nobody_confirms_what_was_not_counted(): void
    {
        $this->yearsNotOpen();
        app(PaymentSourceRegistryInterface::class)->register(PagedPaymentSource::class);
        PagedPaymentSource::$payment = new PaymentDTO(self::FEE, 3_000, '2028-03-10', PaymentMethod::Cash, 'Cuota 2028');
        PagedPaymentSource::$neverEnds = true;

        try {
            Livewire::test(ManagePayments::class)
                ->mountAction(PaymentActions::activationOf(PagedPaymentSource::TYPE))
                ->assertMountedActionModalSee('salvo los de ejercicios aprobados')
                ->assertMountedActionModalDontSee('Al menos');
        } finally {
            PagedPaymentSource::$neverEnds = false;
        }
    }

    public function test_with_all_of_them_counted_and_none_approved_the_confirmation_has_no_exception(): void
    {
        $this->yearsNotOpen();
        $this->paid(on: '2028-03-10');

        Livewire::test(ManagePayments::class)
            ->mountAction(PaymentActions::activationOf(InMemoryPaymentSource::TYPE))
            ->assertMountedActionModalSee('no hay cobros apuntados a mano que se repitan')
            ->assertMountedActionModalDontSee('salvo los de ejercicios aprobados');
    }

    public function test_what_the_dialog_keeps_is_refused_when_it_is_not_what_it_wrote(): void
    {
        $this->paid();

        Livewire::test(ManagePayments::class)
            ->mountAction(PaymentActions::activationOf(InMemoryPaymentSource::TYPE))
            ->setActionData(['confirmation' => true, 'read' => ['x'], 'preview' => ['x'], 'approved' => ['x'], 'approved_why' => ['x'], 'closed' => ['x'], 'closed_why' => ['x'], 'but_approved' => ['x']])
            ->callMountedAction();

        $this->assertSame([PaymentActions::refusal(PaymentRefusal::PreviewChanged)], $this->notices());
        $this->assertDatabaseCount('treasury_payment_sources', 0);
    }

    public function test_every_way_of_telling_them_says_one_and_several(): void
    {
        foreach (['approved', 'closed'] as $group) {
            $this->assertStringStartsWith('Al menos 1 cobro ', PaymentActions::choice('activate.'.$group.'.at_least', 1, ['year' => '2027', 'total' => '30,00 €']));
            $several = PaymentActions::choice('activate.'.$group.'.at_least', 2, ['year' => '2027', 'total' => '30,00 €']);
            $this->assertStringStartsWith('Al menos 2 cobros ', $several);
            $this->assertStringEndsWith('que suman 30,00 € o más', $several);
        }
    }

    public function test_a_year_approved_while_it_was_being_read_brings_nothing_in(): void
    {
        $this->closed($this->year);
        $this->travelTo('2027-06-15 10:00:00');
        $this->paid();
        $page = Livewire::test(ManagePayments::class)->mountAction(PaymentActions::activationOf(InMemoryPaymentSource::TYPE));
        $this->approveYear($this->year->id);

        $page->setActionData(['confirmation' => true])->callMountedAction();

        $this->assertSame([PaymentActions::refusal(PaymentRefusal::PreviewChanged)], $this->notices());
        $this->assertDatabaseCount('treasury_payment_sources', 0);
    }

    public function test_what_keeps_them_from_coming_in_is_told_instead_of_the_dialog(): void
    {
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), [], null));

        Livewire::test(ManagePayments::class)->mountAction(PaymentActions::activationOf(InMemoryPaymentSource::TYPE))->assertActionNotMounted();

        $this->assertSame([PaymentActions::refusal(PaymentRefusal::NoUnclassifiedAccount)], $this->notices());
    }

    public function test_who_only_looks_sees_them_and_changes_nothing(): void
    {
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        Livewire::test(ManagePayments::class)
            ->assertOk()
            ->assertActionHidden(PaymentActions::activationOf(InMemoryPaymentSource::TYPE))
            ->assertActionHidden(PaymentActions::REFRESH);

        $this->actingAs($this->userWith());
        Livewire::test(ManagePayments::class)->assertForbidden();
    }

    public function test_it_follows_the_pass_while_it_goes_on(): void
    {
        Queue::fake();
        $this->followPayments();

        $page = Livewire::test(ManagePayments::class)->assertSee('Comparando sus cobros con el libro')->instance();
        $this->assertInstanceOf(ManagePayments::class, $page);
        $this->assertSame('5s', $page->getTable()->getPollingInterval());
    }

    public function test_what_cannot_be_read_is_told_with_what_its_source_says_of_it(): void
    {
        $this->paid(0);
        $this->followPayments();

        Livewire::test(ManagePayments::class)->assertSee(['Un cobro no se ha podido leer', InMemoryPaymentSource::NEUTRAL_TITLE]);
    }

    public function test_the_payer_is_shown_to_whoever_may_see_it_alone(): void
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->paid(on: '2026-12-01', id: 'later', payer: 'Luis Gil');
        $this->announce(PaymentNotice::Recorded, 'later');
        $view = fn () => Livewire::test(ViewTreasuryEntry::class, ['record' => $this->theEntry()->id]);

        Livewire::test(ListTreasuryEntries::class)->assertSee(InMemoryPaymentSource::NEUTRAL_TITLE)->assertDontSee('Ana Pérez');
        $view()->assertSee(InMemoryPaymentSource::NEUTRAL_TITLE)->assertDontSee('Ana Pérez');

        InMemoryPaymentSource::letSeePayers(auth()->user());
        Livewire::test(ListTreasuryEntries::class)->assertSee('Ana Pérez');
        $view()->assertSee(['Ana Pérez', 'Automática, desde otro módulo', '/admin/cobros/'.self::FEE]);
        Livewire::test(ManagePayments::class)->assertSee('Luis Gil');
    }

    public function test_only_where_it_is_filed_and_its_notes_are_edited(): void
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);

        Livewire::test(EditTreasuryEntry::class, ['record' => $this->theEntry()->id])
            ->assertSee('sigue a su origen')
            ->assertFormFieldDisabled('kind')
            ->assertFormFieldDisabled('occurred_on')
            ->assertFormFieldDisabled('amount')
            ->assertFormFieldDisabled('concept')
            ->assertFormFieldHidden('counterparty')
            ->fillForm(['account_id' => $this->accounts['cash'], 'category_id' => $this->usual('Donaciones'), 'notes' => 'En mano'])
            ->set('data.amount', '1')
            ->set('data.concept', 'Otro')
            ->call('save')
            ->assertHasNoFormErrors();

        $entry = $this->theEntry();
        $this->assertSame([3_000, 'Cuota 2026', 'Caja', 'Donaciones', 'En mano'], [$entry->effect_cents, $entry->concept, $entry->account->name, $entry->category?->name, $entry->notes]);
    }

    public function test_the_category_of_the_grants_is_offered_only_to_one_by_hand(): void
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $grants = $this->usual('Subvenciones de la actividad');
        $byHand = $this->anEntry(EntryKind::Income);
        $offers = static fn (bool $offered): Closure => static fn (Select $field): bool => array_key_exists($grants, $field->getOptions()) === $offered;

        Livewire::test(EditTreasuryEntry::class, ['record' => $byHand->id])->assertFormFieldExists('category_id', $offers(true));
        Livewire::test(EditTreasuryEntry::class, ['record' => $this->theEntry()->id])
            ->assertFormFieldExists('category_id', $offers(false))
            ->fillForm(['category_id' => $grants])
            ->call('save')
            ->assertHasFormErrors(['category_id']);

        $this->assertNotSame($grants, $this->theEntry()->category_id);
    }

    public function test_it_is_neither_deleted_nor_undone_by_hand(): void
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $entry = $this->theEntry();

        Livewire::test(ListTreasuryEntries::class)
            ->assertTableActionHidden(DeleteAction::class, $entry)
            ->assertTableActionHidden(PaymentActions::KEEP, $entry)
            ->assertTableActionHidden(PaymentActions::ANNUL, $entry);

        $this->approved($this->year);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->assertActionHidden(EntryActions::REVERSE);
    }

    public function test_they_are_filtered_by_where_they_come_from(): void
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $byHand = $this->anEntry();
        $automatic = $this->theEntry();

        Livewire::test(ListTreasuryEntries::class)
            ->filterTable('origin', 'automatic')
            ->assertCanSeeTableRecords([$automatic])
            ->assertCountTableRecords(1)
            ->filterTable('origin', 'by_hand')
            ->assertCountTableRecords(1)
            ->assertTableActionVisible(DeleteAction::class, TreasuryEntryModel::query()->findOrFail($byHand->id));
    }

    public function test_the_row_marks_what_somebody_has_to_look_at(): void
    {
        $this->followPayments();
        $this->paid(method: PaymentMethod::Other);
        $this->announce(PaymentNotice::Recorded);
        $page = Livewire::test(ListTreasuryEntries::class)->instance();
        $this->assertInstanceOf(ListTreasuryEntries::class, $page);
        $this->assertSame(['Pendiente de clasificar'], $page->marksOf($this->theEntry()));

        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);
        $this->assertSame(['Pendiente de clasificar', 'Origen no disponible'], $page->marksOf($this->theEntry()));
        $this->assertSame([], $page->marksOf(TreasuryEntryModel::query()->findOrFail($this->anEntry(accountId: $this->accounts['unclassified'])->id)));
    }

    public function test_one_waiting_that_its_source_lost_is_annulled_from_its_page(): void
    {
        $this->followPayments();
        $this->paid(on: '2026-07-01');
        $this->announce(PaymentNotice::Recorded);
        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);
        $payment = TreasuryPaymentModel::query()->sole();

        Livewire::test(ManagePayments::class)
            ->assertSee('Con fecha futura · Origen no disponible')
            ->callAction(TestAction::make(PaymentActions::ANNUL)->table($payment), ['confirmation' => true])
            ->assertHasNoActionErrors()
            ->assertCountTableRecords(0);

        $this->assertSame('annulled', $payment->refresh()->state);
    }

    /**
     * Those nobody would see otherwise: the ledger has no entry of it, and it waits for nothing
     */
    public function test_one_that_keeps_vouchers_is_there_until_they_are_deleted(): void
    {
        [$entry, $file, $payment] = $this->keepingVouchers();

        $page = Livewire::test(ManagePayments::class)
            ->assertCanSeeTableRecords([$payment])
            ->assertSee(['Guarda 2 justificantes', 'Anterior al primer ejercicio'])
            ->mountAction(TestAction::make(PaymentActions::VOUCHERS)->table($payment))
            ->assertMountedActionModalSee(['Abrir el fichero', 'https://example.org/recibo'])
            ->unmountAction()
            ->mountAction(TestAction::make(PaymentActions::DELETE_VOUCHERS)->table($payment))
            ->callMountedAction()
            ->assertHasActionErrors(['confirmation']);
        $this->assertDatabaseCount('treasury_vouchers', 2);

        $page->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors()->assertCountTableRecords(0);

        $this->assertDatabaseCount('treasury_vouchers', 0);
        $this->assertSame([$file->path], $this->store()->released);
        $this->assertSame('before_start', $payment->refresh()->state);
        $this->assertSame(['Justificantes borrados'], $this->notices());
        $this->assertSame(
            ['vouchers_deleted', auth()->id(), ['voucher_file 1: pdf '.$file->bytes.' → -', 'voucher_url 2: https://example.org/recibo → -']],
            array_last($this->history(ChangeSubject::Entry, $entry)),
        );
        Livewire::test(ListTreasuryEntries::class)->mountAction(ChangeHistory::DELETED_ENTRIES)->assertMountedActionModalSee('Justificantes borrados mientras el cobro esperaba');
    }

    public function test_the_vouchers_of_one_kept_by_hand_that_waits_since_have_a_way_out_too(): void
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $this->attach();
        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);
        app(PaymentFollowerInterface::class)->keep((string) $this->payment()?->id, null);
        app(FiscalYearServiceInterface::class)->delete($this->year->id, null);
        $payment = TreasuryPaymentModel::query()->sole();

        Livewire::test(ManagePayments::class)
            ->assertSee(['Pendiente de ejercicio', 'Guarda 2 justificantes'])
            ->callAction(TestAction::make(PaymentActions::DELETE_VOUCHERS)->table($payment), ['confirmation' => true])
            // It still waits, without them
            ->assertCanSeeTableRecords([$payment])
            ->assertDontSee('Guarda 2 justificantes')
            ->assertTableActionHidden(PaymentActions::VOUCHERS, $payment)
            ->assertTableActionHidden(PaymentActions::DELETE_VOUCHERS, $payment);
        $this->assertDatabaseCount('treasury_vouchers', 0);
    }

    public function test_who_only_looks_opens_them_and_deletes_none(): void
    {
        [, , $payment] = $this->keepingVouchers();
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));

        Livewire::test(ManagePayments::class)
            ->assertTableActionVisible(PaymentActions::VOUCHERS, $payment)
            ->assertTableActionHidden(PaymentActions::DELETE_VOUCHERS, $payment);
    }

    public function test_those_that_came_back_with_the_dialog_open_are_not_deleted(): void
    {
        [, , $payment] = $this->keepingVouchers();
        $page = Livewire::test(ManagePayments::class)->mountAction(TestAction::make(PaymentActions::DELETE_VOUCHERS)->table($payment));
        $this->paid();
        $this->announce(PaymentNotice::Changed);

        $page->setActionData(['confirmation' => true])->callMountedAction();

        $this->assertDatabaseCount('treasury_vouchers', 2);
        $this->assertSame([], $this->store()->released);
        $this->assertCount(1, $this->notices());
    }

    /**
     * One said to be before the first year once it had vouchers
     *
     * @return array{string, VoucherFile, TreasuryPaymentModel} the entry it had, its file and the payment
     */
    private function keepingVouchers(): array
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        $entry = $this->theEntry()->id;
        $file = $this->attach();
        $this->paid(on: '2025-12-31');
        $this->announce(PaymentNotice::Changed);

        return [$entry, $file, TreasuryPaymentModel::query()->sole()];
    }

    private function attach(): VoucherFile
    {
        $file = $this->aFile();
        app(VoucherServiceInterface::class)->save($this->theEntry()->id, new VoucherList([new Voucher(null, null, file: $file), new Voucher(null, 'https://example.org/recibo')]), new VoucherList()->fingerprint(), null);

        return $file;
    }

    public function test_one_its_source_lost_is_told_and_looked_at(): void
    {
        $entry = $this->lostOne();

        $list = Livewire::test(ListTreasuryEntries::class)
            ->assertSee('1 cobro con el origen no disponible.')
            ->filterTable('notice', 'source_unavailable')
            ->assertCanSeeTableRecords([$entry]);
        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])->assertSee('Decide si el dinero se recibió.');

        $list->mountAction(TestAction::make(PaymentActions::KEEP)->table($entry))->callMountedAction()->assertHasActionErrors(['confirmation']);
        $this->assertNotNull($this->payment()?->unavailable_since);
        $list->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors();

        $this->assertNull($this->payment()->unavailable_since);
        $this->assertSame(['Cobro conservado'], $this->notices());
        Livewire::test(ListTreasuryEntries::class)->assertDontSee('origen no disponible.');
    }

    public function test_one_its_source_lost_is_annulled_and_leaves_its_trace(): void
    {
        $entry = $this->lostOne();

        Livewire::test(ViewTreasuryEntry::class, ['record' => $entry->id])
            ->callAction(PaymentActions::ANNUL, ['confirmation' => true])
            ->assertRedirect(TreasuryEntryResource::getUrl());

        $this->assertSame([], $this->entered());
        Livewire::test(ListTreasuryEntries::class)->mountAction(ChangeHistory::DELETED_ENTRIES)->assertMountedActionModalSee('Cobro revisado y anulado');
    }

    public function test_one_looked_at_with_the_dialog_open_is_told(): void
    {
        $entry = $this->lostOne();
        $page = Livewire::test(ListTreasuryEntries::class)->mountAction(TestAction::make(PaymentActions::ANNUL)->table($entry));
        app(PaymentFollowerInterface::class)->keep((string) $this->payment()?->id, null);

        $page->setActionData(['confirmation' => true])->callMountedAction();

        $this->assertSame([PaymentActions::refusal(PaymentRefusal::NotUnavailable)], $this->notices());
        $this->assertCount(1, $this->entered());
    }

    public function test_the_ledger_tells_those_not_entered(): void
    {
        $this->followPayments();
        $this->paid(on: '2026-07-01');
        $this->announce(PaymentNotice::Recorded);

        Livewire::test(ListTreasuryEntries::class)
            ->assertSee(['1 cobro automático sin apuntar.', TreasuryEntryResource::getUrl('payments')])
            ->assertDontSee('con un cambio sin apuntar');
        Livewire::test(ManagePayments::class)->assertCanSeeTableRecords(TreasuryPaymentModel::query()->get());
    }

    public function test_the_history_says_nobody_wrote_it(): void
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);

        Livewire::test(ViewTreasuryEntry::class, ['record' => $this->theEntry()->id])
            ->mountAction(ChangeHistory::ENTRY)
            ->assertMountedActionModalSee(['Apuntada automáticamente', 'Automático ·']);
    }

    public function test_a_closed_year_out_of_date_says_so(): void
    {
        $this->followPayments();
        $this->closed($this->year);
        $this->paid();
        $this->announce(PaymentNotice::Recorded);

        Livewire::test(ListFiscalYears::class)->assertSee('Cerrado, desfasado');
        Livewire::test(ViewFiscalYear::class, ['record' => $this->year->id])->assertSee('Para aprobarlo hay que reabrirlo y cerrarlo otra vez.');
    }

    public function test_deleting_a_year_says_how_many_go_back_to_wait(): void
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);

        Livewire::test(ViewFiscalYear::class, ['record' => $this->year->id])
            ->mountAction('delete')
            ->assertMountedActionModalSee('El cobro automático que tiene saldrá del libro')
            ->setActionData(['confirmation' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertFalse(app(FiscalYearServiceInterface::class)->hasYears());
        $this->assertSame('fiscal_year', $this->payment()?->waits_for);
    }

    private function lostOne(): TreasuryEntryModel
    {
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        InMemoryPaymentSource::remove(self::FEE);
        $this->announce(PaymentNotice::Changed);

        return $this->theEntry();
    }

    /**
     * 2026 approved, 2027 closed and 2028 open, on a day of 2028
     */
    private function yearsNotOpen(): void
    {
        $this->travelTo('2028-06-15 10:00:00');
        $second = app(FiscalYearServiceInterface::class)->openNext(null);
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved($this->year);
        $this->closed($second);
    }
}
