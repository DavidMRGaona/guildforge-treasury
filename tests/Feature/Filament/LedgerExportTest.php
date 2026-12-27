<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Payments\PaymentNotice;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Repositories\AccountRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource\Pages\ListTreasuryEntries;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Support\ExportAction;
use Modules\Treasury\Filament\Support\LedgerExport;
use Modules\Treasury\Infrastructure\Export\ExportFailedException;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\ReadsExports;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use RuntimeException;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * The ledger as a workbook or as CSV: what its list shows
 */
final class LedgerExportTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use FollowsPayments;
    use InteractsWithModulePanel;
    use ReadsExports;
    use StoresVoucherFiles;

    private const array HEADERS = ['Fecha', 'Ejercicio', 'Tipo', 'Concepto', 'Proveedor o pagador', 'Partida', 'Actividad', 'Subvenciones', 'Cuenta', 'A la cuenta', 'Importe', 'Traspaso', 'Nº de documento', 'Origen'];

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryGrantResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $this->firstYear();
    }

    public function test_every_entry_goes_with_what_an_accountant_asks_for(): void
    {
        $grant = $this->aGrant($this->anActivity()->id);
        $cash = $this->anAccount('Bote', AccountType::Cash);
        $data = $this->entryData(cents: 30_000, on: '2026-03-02', categoryId: $this->usual('Premios en especie'), concept: 'Trofeos', counterparty: 'Trofeos García', notes: 'Nota de la junta', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 20_000)]);
        $voucher = static fn (?string $number): Voucher => new Voucher(null, 'https://example.com/f.pdf', $number, new DateTimeImmutable('2026-02-20'), 'B12345674');
        app(EntryServiceInterface::class)->create($data, new VoucherList([$voucher('F-1'), $voucher(null), $voucher('F-2')]), null);
        $this->anEntry(EntryKind::Transfer, 5_000, '2026-03-03', toAccountId: $cash->id, concept: 'Cambio');
        $this->anEntry(EntryKind::Equity, 7_000, '2026-03-04', categoryId: $this->anEquityCategory('Préstamo de la federación', EquityKind::Loan)->id, movement: EquityMovement::LoanReceived, concept: 'Préstamo');
        $this->anEntry(EntryKind::Income, 1_050, '2026-03-05', concept: 'Rifa');

        $bytes = $this->export(Livewire::test(ListTreasuryEntries::class), 'xlsx');
        $sheets = $this->workbook($bytes);
        $bank = 'Banco';

        $this->assertSame('Libro de tesorería 15/06/2026', $this->titleOf($bytes));
        $this->assertSame(['Libro', 'Resumen'], array_keys($sheets));
        // The newest first, as in the list
        $this->assertSame([
            self::HEADERS,
            ['2026-03-05', '2026', 'Ingreso', 'Rifa', '', 'Donaciones', '', '', $bank, '', 10.5, '', '', 'A mano'],
            ['2026-03-04', '2026', 'Préstamo recibido', 'Préstamo', '', 'Préstamo de la federación', '', '', $bank, '', 70, '', '', 'A mano'],
            ['2026-03-03', '2026', 'Traspaso entre cuentas', 'Cambio', '', '', '', '', $bank, 'Bote', '', 50, '', 'A mano'],
            ['2026-03-02', '2026', 'Gasto', 'Trofeos', 'Trofeos García', 'Premios en especie', 'Jornadas 2026', 'Ayuntamiento · 2026/14: 200,00 € (gasto)', $bank, '', -300, '', 'F-1 | F-2', 'A mano'],
        ], $sheets['Libro']);
        $this->assertSame([
            ['Asociación', app(SiteBrandingServiceInterface::class)->siteName()], ['Descargado el', '2026-06-15'], ['Qué lleva', 'Ejercicio: 2026'],
            ['Entradas', 4], ['Ingresos', 10.5], ['Gastos', 300], ['Diferencia', -289.5], ['Préstamos, fianzas y fondos de terceros', 70],
        ], $sheets['Resumen']);
    }

    /**
     * Its number is all there is of it here: neither a link it has not, nor where its file is
     */
    public function test_a_voucher_that_is_only_a_file_goes_by_its_number(): void
    {
        $this->anEntry(on: '2026-03-01', concept: 'Sin número', vouchers: [new Voucher(null, null, file: $this->aFile())]);
        $this->anEntry(on: '2026-03-02', concept: 'Con número', vouchers: [new Voucher(null, null, file: $this->aFile()), new Voucher(null, null, 'F-7', file: $this->aFile())]);

        $sheets = $this->workbook($this->export(Livewire::test(ListTreasuryEntries::class), 'xlsx'));
        $csv = $this->csvRows($this->export(Livewire::test(ListTreasuryEntries::class), 'csv'));

        foreach ([$sheets['Libro'], $csv] as $rows) {
            $this->assertSame([['Con número', 'F-7'], ['Sin número', '']], array_map(static fn (array $row): array => [$row[3], $row[12]], array_slice($rows, 1)));
        }
        $this->assertStringNotContainsString('treasury/vouchers', (string) json_encode([$sheets, $csv], JSON_UNESCAPED_SLASHES));
    }

    public function test_it_takes_what_the_list_shows_and_in_its_order(): void
    {
        $this->travelTo('2027-06-15 10:00:00');
        app(FiscalYearServiceInterface::class)->openNext(null);
        foreach (['Luz' => '2026-04-01', 'Luz de enero' => '2027-01-10', 'Agua' => '2027-02-10', 'Luz de marzo' => '2027-03-10'] as $concept => $on) {
            $this->anEntry(on: $on, concept: $concept);
        }
        $page = Livewire::test(ListTreasuryEntries::class)->searchTable('Luz')->sortTable('occurred_on');

        $sheets = $this->workbook($this->export($page, 'xlsx'));

        $this->assertSame(['Concepto', 'Luz de enero', 'Luz de marzo'], array_column($sheets['Libro'], 3));
        $this->assertSame(['Qué lleva', "Buscar: Luz\nEjercicio: 2027"], $sheets['Resumen'][2]);
        $this->assertSame(['Concepto', 'Luz de enero', 'Luz de marzo'], array_column($this->csvRows($this->export($page, 'csv')), 3));

        $page->searchTable()->filterTable('fiscal_year_id', null);
        $sheets = $this->workbook($this->export($page, 'xlsx'));
        $this->assertCount(5, $sheets['Libro']);
        $this->assertSame(['Qué lleva', 'Todo el libro'], $sheets['Resumen'][2]);
    }

    public function test_nothing_in_it_runs_and_an_expense_is_still_a_number(): void
    {
        $this->anEntry(cents: 1_234, concept: '=HYPERLINK("https://example.com")');

        $page = Livewire::test(ListTreasuryEntries::class);
        $row = $this->workbook($this->export($page, 'xlsx'))['Libro'][1];
        $this->assertSame(["'=HYPERLINK(\"https://example.com\")", -12.34], [$row[3], $row[10]]);
        $row = $this->csvRows($this->export($page, 'csv'))[1];
        $this->assertSame(["'=HYPERLINK(\"https://example.com\")", '-12,34'], [$row[3], $row[10]]);
    }

    public function test_a_correction_and_an_empty_ledger_are_told_too(): void
    {
        $page = Livewire::test(ListTreasuryEntries::class);
        $this->assertSame([self::HEADERS], $this->workbook($this->export($page, 'xlsx'))['Libro']);

        $this->travelTo('2027-06-15 10:00:00');
        $entry = $this->anEntry(concept: 'Material');
        $first = app(FiscalYearRepositoryInterface::class)->find($entry->fiscalYearId) ?? $this->fail();
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved($first);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-03-01'), Money::fromCents(400), 'Una parte', 'Devuelto'));

        $row = $this->workbook($this->export(Livewire::test(ListTreasuryEntries::class), 'xlsx'))['Libro'][1];
        $this->assertSame(['Gasto (contraasiento)', 'Una parte', 4], [$row[2], $row[3], $row[10]]);
    }

    /**
     * Not even for whoever would read the name on the page
     */
    public function test_who_paid_what_another_module_collected_is_never_told(): void
    {
        InMemoryPaymentSource::install($this->app);
        InMemoryPaymentSource::letSeePayers(auth()->user());
        $bank = app(AccountRepositoryInterface::class)->all()[0]->id;
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['transfer' => $bank], $this->anAccount('Por clasificar')->id));
        $this->paid(payer: 'Ana Pérez');
        $this->followPayments();
        $page = Livewire::test(ListTreasuryEntries::class)->assertSee('Ana Pérez');

        foreach (['xlsx', 'csv'] as $format) {
            $bytes = $this->export($page, $format);
            $rows = $format === 'csv' ? $this->csvRows($bytes) : $this->workbook($bytes)['Libro'];
            $this->assertSame(app(InMemoryPaymentSource::class)->label(), array_last($rows[1]));
            $this->assertStringNotContainsString('Ana', (string) json_encode($rows, JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_only_with_the_permission_and_also_while_somebody_only_looks(): void
    {
        $page = Livewire::test(ListTreasuryEntries::class);
        $page->assertActionVisible(ExportAction::NAME);
        $instance = $page->instance();
        $this->assertInstanceOf(ListTreasuryEntries::class, $instance);
        $this->assertTrue(ReadOnlyActions::allows($instance->getAction(ExportAction::NAME) ?? $this->fail()));

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));
        Livewire::test(ListTreasuryEntries::class)->assertActionHidden(ExportAction::NAME);
    }

    public function test_it_comes_out_while_an_administrator_only_looks(): void
    {
        $target = $this->userWith(TreasuryPermissions::VIEW_ANY);
        $this->actingAs($target);
        $this->anEntry(concept: 'Luz');
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $target, ImpersonationMode::ReadOnly, 'log-id');

        $this->assertSame('Luz', $this->csvRows($this->export(Livewire::test(ListTreasuryEntries::class), 'csv'))[1][3]);
    }

    public function test_the_dialog_says_that_there_may_be_names_in_it(): void
    {
        Livewire::test(ListTreasuryEntries::class)
            ->mountAction(ExportAction::NAME)
            ->assertActionDataSet(['format' => 'xlsx'])
            ->assertMountedActionModalSee('pueden llevar nombres de personas')
            ->setActionData(['format' => 'pdf'])
            ->callMountedAction()
            ->assertHasActionErrors(['format']);
    }

    public function test_a_file_that_cannot_be_written_is_told_and_only_its_kind_is_reported(): void
    {
        Exceptions::fake();
        $this->app->bind(XlsxWorkbook::class, static fn () => throw new QueryException('pgsql', 'select * from entries where concept like ?', ['Ana Pérez'], new RuntimeException('Ana Pérez')));

        Livewire::test(ListTreasuryEntries::class)
            ->callAction(ExportAction::NAME, ['format' => 'xlsx'])
            ->assertNotified('No se ha podido crear el fichero. Vuelve a intentarlo.');
        Exceptions::assertReported(static fn (ExportFailedException $exception): bool => str_contains($exception->getMessage(), QueryException::class.' in ')
            && str_contains($exception->getMessage(), ', after '.RuntimeException::class.' in ')
            && ! str_contains($exception->getMessage(), 'Ana') && ! $exception->getPrevious() instanceof \Throwable
            // Where it failed, and not where it was caught, so «Errores» tells one from another
            && basename($exception->getFile()) === 'LedgerExportTest.php');
    }

    /**
     * What Laravel makes of a warning of PHP is no RuntimeException
     */
    public function test_a_disk_that_cannot_be_written_is_told_too(): void
    {
        Exceptions::fake();
        $this->app->instance(XlsxWorkbook::class, new XlsxWorkbook('/nowhere/at/all'));

        Livewire::test(ListTreasuryEntries::class)
            ->callAction(ExportAction::NAME, ['format' => 'xlsx'])
            ->assertNotified('No se ha podido crear el fichero. Vuelve a intentarlo.');
        Exceptions::assertReported(static fn (ExportFailedException $exception): bool => str_contains($exception->getMessage(), 'ErrorException in XlsxWorkbook.php')
            && ! str_contains($exception->getMessage(), 'nowhere') && basename($exception->getFile()) === 'XlsxWorkbook.php');
    }

    /**
     * As the list says it: an entry may be of the grant only in part
     */
    public function test_filtered_by_a_grant_it_says_what_is_of_it(): void
    {
        $grant = $this->aGrant();
        $other = $this->aGrant($grant->activityId, reference: 'Cultura');
        $this->anEntry(EntryKind::Income, 50_000, categoryId: $this->usual('Subvenciones de la actividad'), grants: [$this->share($grant, GrantShareKind::Received, 40_000), $this->share($other, GrantShareKind::Received, 10_000)]);
        $this->anEntry(cents: 30_000, grants: [$this->share($grant, GrantShareKind::Spent, 20_000)]);
        $this->anEntry(cents: 1_000, grants: [$this->share($grant, GrantShareKind::Repaid, 1_000)]);
        $this->anEntry(cents: 9_900);

        $page = Livewire::test(ListTreasuryEntries::class);
        $this->assertStringNotContainsString('de esta subvención', (string) json_encode($this->workbook($this->export($page, 'xlsx'))['Resumen'], JSON_UNESCAPED_UNICODE));
        $page->filterTable('grant', $grant->id)->assertSee('cobrado 400,00 € · aplicado 200,00 € · reintegrado 10,00 €');
        $summary = $this->workbook($this->export($page, 'xlsx'))['Resumen'];
        $this->assertSame([['Cobrado de esta subvención', 400], ['Aplicado a esta subvención', 200], ['Reintegrado de esta subvención', 10]], array_slice($summary, 8));
    }

    public function test_what_was_searched_is_told_as_it_was_written(): void
    {
        $page = Livewire::test(ListTreasuryEntries::class)->searchTable('<3 mesas & sillas');

        $this->assertStringContainsString('Buscar: <3 mesas & sillas', $this->workbook($this->export($page, 'xlsx'))['Resumen'][2][1] ?? '');
    }

    /**
     * It is read in parts, with as many queries for each whatever there is in it, and says the same
     */
    public function test_a_long_ledger_is_read_in_parts(): void
    {
        InMemoryPaymentSource::install($this->app);
        $bank = app(AccountRepositoryInterface::class)->all()[0]->id;
        $this->saveSettings(new TreasurySettings(StartMonth::of(1), ['transfer' => $bank], $this->anAccount('Por clasificar')->id));
        $grant = $this->aGrant();
        $voucher = static fn (string $number): Voucher => new Voucher(null, 'https://example.com/f.pdf', $number);

        // All of the same day, so only their order of entry tells them apart
        $enter = function (int $number) use ($grant, $voucher): void {
            $id = '0197b1f0-0000-7000-8000-00000000000'.$number;
            $this->paid(on: '2026-03-01', id: $id);
            $this->announce(PaymentNotice::Recorded, $id);
            $this->anEntry(concept: 'Gasto '.$number, vouchers: [$voucher('A-'.$number), $voucher('B-'.$number)], activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 100)]);
        };
        $read = static function (int $part): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $rows = iterator_to_array(new LedgerExport(TreasuryEntryModel::query()->orderBy('occurred_on')->orderByDesc('id'), [], part: max(1, $part))->rows(), false);
            DB::disableQueryLog();

            return [$rows, count(DB::getQueryLog())];
        };
        $this->followPayments();
        $enter(1);
        [$two, $queriesOfTwo] = $read(500);
        array_map($enter, [2, 3, 4]);
        [$eight, $queriesOfEight] = $read(500);
        [$inParts, $queriesInParts] = $read(2);

        $this->assertSame([2, 8], [count($two), count($eight)]);
        $this->assertSame(['Gasto 4', 'Cuota 2026', 'Gasto 3'], array_slice(array_column($eight, 3), 0, 3));
        $this->assertEquals($eight, $inParts);
        // Nothing is asked entry by entry: one asks which they are, and each part asks the same
        $this->assertSame($queriesOfTwo, $queriesOfEight);
        $this->assertSame(1 + 4 * ($queriesOfEight - 1), $queriesInParts);
    }
}
