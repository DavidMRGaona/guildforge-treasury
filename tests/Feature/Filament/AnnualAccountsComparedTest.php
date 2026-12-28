<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\AccountType;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Support\ExportAction;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsExports;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The annual accounts out of the panel, next to those the year before was closed with
 */
final class AnnualAccountsComparedTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsExports;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $before;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-06-15 10:00:00');
        $this->registerOnAdminPanel([FiscalYearResource::class, TreasuryAccountResource::class, TreasuryActivityResource::class, TreasuryBudgetResource::class, TreasuryEntryResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class, TreasuryStatementLineResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $this->twoYears();
    }

    /**
     * What only one of the years had is 0,00 € in the other, also what only the one before had. The
     * categories, the accounts and the years of what is pending have no figure of the year before.
     */
    public function test_the_sheet_compares_the_lines_and_the_sections(): void
    {
        $this->approved($this->before);

        $this->assertSame([
            ['Línea y partida', '2027', '2026'],
            ['Subvenciones, donaciones y legados imputados al excedente del ejercicio', '400,00 €', '1.000,00 €'], ['Donaciones', '400,00 €', ''],
            ['Ayudas no monetarias', '0,00 €', '-50,00 €'],
            ['Otros gastos de la actividad', '-225,00 €', '-390,00 €'], ['Alquiler del local', '-200,00 €', ''], ['Suministros', '-25,00 €', ''],
            ['Excedente del ejercicio', '175,00 €', '560,00 €'],
        ], $this->table('1. Cuenta de resultados'));
        $this->assertSame([
            ['Qué se tiene y qué se debe', '2027', '2026'],
            ['En caja o en el banco', '1.020,00 €', '710,00 €'], ['Banco', '920,00 €', ''], ['Bote', '100,00 €', ''],
            ['Fianzas entregadas', '0,00 €', '40,00 €'],
            ['Total de lo que se tiene', '1.020,00 €', '750,00 €'],
            ['Préstamos por devolver', '70,00 €', '0,00 €'],
            ['Pendiente de pago', '115,00 €', '90,00 €'], ['Pendiente de pago, de 2026', '90,00 €', ''], ['Pendiente de pago, de 2027', '25,00 €', ''],
            ['Total de lo que se debe', '185,00 €', '90,00 €'],
            ['Fondo social inicial', '100,00 €', '100,00 €'], ['Excedentes de ejercicios anteriores', '560,00 €', '0,00 €'], ['Excedente del ejercicio', '175,00 €', '560,00 €'],
            ['Patrimonio neto', '835,00 €', '660,00 €'],
        ], $this->table('2. Balance'));
        $this->sheet()->assertDontSee(['Ejercicio anterior', 'Préstamo de Ana', 'Fianza del local', 'treasury::']);
    }

    public function test_the_first_year_has_nothing_to_be_compared_with(): void
    {
        $this->approved($this->before);
        $this->year = $this->before;

        $this->assertSame(['Línea y partida', 'Importe'], $this->table('1. Cuenta de resultados')[0]);
        $this->assertSame([['Qué se tiene y qué se debe', 'Importe'], ['Banco', '710,00 €']], array_slice($this->table('2. Balance'), 0, 2));
        $this->sheet()->assertDontSee('Ejercicio anterior');
        $this->assertSame(['Apartado', 'Importe'], $this->book()['Balance'][0]);
        $this->assertNotContains('Ejercicio anterior', array_column($this->book()['Datos'], 0));
    }

    /**
     * What was closed, never what the ledger or the catalogues say now
     */
    public function test_the_figures_are_those_it_was_closed_with(): void
    {
        $this->approved($this->before);
        $this->approved($this->year);
        [$result, $balance] = [$this->table('1. Cuenta de resultados'), $this->table('2. Balance')];
        DB::table('treasury_entries')->update(['effect_cents' => 1, 'amount_cents' => 1]);
        DB::table('treasury_categories')->update(['name' => DB::raw("'Otro nombre ' || id")]);
        DB::table('treasury_pendings')->update(['amount_cents' => 1]);

        $this->assertSame([$result, $balance], [$this->table('1. Cuenta de resultados'), $this->table('2. Balance')]);
    }

    public function test_one_closed_with_the_first_format_is_compared_too(): void
    {
        $this->approved($this->before);
        $row = TreasuryAnnualAccountsModel::query()->where('fiscal_year_id', $this->before->id)->sole();
        $row->update(['figures' => str_replace('"format":2', '"format":1', (string) $row->figures)]);

        $this->assertSame(['Excedente del ejercicio', '175,00 €', '560,00 €'], array_last($this->table('1. Cuenta de resultados')));
    }

    public function test_one_the_assembly_has_not_approved_is_compared_and_said(): void
    {
        $this->closed($this->before);

        $this->assertSame(['Línea y partida', '2027', '2026'], $this->table('1. Cuenta de resultados')[0]);
        $this->sheet()->assertSeeInOrder(['Ejercicio anterior', 'Las cifras de 2026 están pendientes de que las apruebe la asamblea.', '1. Cuenta de resultados']);
        $this->assertContains(['Ejercicio anterior', 'Las cifras de 2026 están pendientes de que las apruebe la asamblea.'], $this->book()['Datos']);
    }

    /**
     * @return array<string, array{Closure(self): mixed, string}>
     */
    public static function notCompared(): array
    {
        return [
            'still open' => [static fn () => null, 'No se compara con 2026 porque ese ejercicio sigue abierto.'],
            'out of date' => [static function (self $test): void {
                $test->closed($test->before);
                TreasuryFiscalYearModel::query()->whereKey($test->before->id)->update(['outdated_since' => now()]);
            }, 'No se compara con 2026 porque su libro cambió después de cerrarlo.'],
            'a copy nobody can read' => [static function (self $test): void {
                $test->approved($test->before);
                $test->closed($test->year);
                TreasuryAnnualAccountsModel::query()->where('fiscal_year_id', $test->before->id)->update(['figures' => '{}']);
            }, 'No se compara con 2026 porque no se puede leer la copia de sus cuentas.'],
        ];
    }

    /**
     * Nothing is worked out in its place
     *
     * @param  Closure(self): mixed  $given
     */
    #[DataProvider('notCompared')]
    public function test_it_says_why_it_is_not_compared(Closure $given, string $why): void
    {
        $given($this);

        $this->sheet()->assertOk()->assertSeeInOrder(['Ejercicio anterior', $why, '1. Cuenta de resultados']);
        $this->assertSame(['Línea y partida', 'Importe'], $this->table('1. Cuenta de resultados')[0]);
        $this->assertSame(['Excedente del ejercicio', '175,00 €'], array_last($this->table('1. Cuenta de resultados')));
        $book = $this->book();
        $this->assertContains(['Ejercicio anterior', $why], $book['Datos']);
        $this->assertSame(['Apartado', 'Importe'], $book['Balance'][0]);
        $this->assertStringNotContainsString('Importe de', $this->csv());
    }

    public function test_the_workbook_compares_the_same(): void
    {
        $this->approved($this->before);

        $book = $this->book();

        $this->assertSame([
            ['Línea del modelo', '2027', '2026'],
            ['Subvenciones, donaciones y legados imputados al excedente del ejercicio', 400, 1000], ['Ayudas no monetarias', 0, -50], ['Otros gastos de la actividad', -225, -390],
            ['Excedente del ejercicio', 175, 560],
        ], $book['Cuenta de resultados']);
        $this->assertSame([
            ['Apartado', 'Detalle', '2027', '2026'],
            ['En caja o en el banco', '', 1020, 710], ['En caja o en el banco', 'Banco', 920, ''], ['En caja o en el banco', 'Bote', 100, ''],
            ['Fianzas entregadas', '', 0, 40], ['Total de lo que se tiene', '', 1020, 750],
            ['Préstamos por devolver', '', 70, 0],
            ['Pendiente de pago', '', 115, 90], ['Pendiente de pago', 'Pendiente de pago, de 2026', 90, ''], ['Pendiente de pago', 'Pendiente de pago, de 2027', 25, ''],
            ['Total de lo que se debe', '', 185, 90],
            ['Fondo social inicial', '', 100, 100], ['Excedentes de ejercicios anteriores', '', 560, 0], ['Excedente del ejercicio', '', 175, 560], ['Patrimonio neto', '', 835, 660],
        ], $book['Balance']);
    }

    /**
     * Whatever reads it already finds every row it found, in its place. After them, each figure of the
     * year before has the one of this year to be put next to: also a section told by its parts until now.
     */
    public function test_the_csv_keeps_its_rows_and_adds_those_of_the_year_before(): void
    {
        $this->closed($this->before);
        TreasuryFiscalYearModel::query()->whereKey($this->before->id)->update(['outdated_since' => now()]);
        $rows = $this->csvRows($this->csv());
        TreasuryFiscalYearModel::query()->whereKey($this->before->id)->update(['outdated_since' => null]);

        $compared = $this->csvRows($this->csv());

        $this->assertSame($rows, array_slice($compared, 0, count($rows)));
        $added = array_slice($compared, count($rows));
        $this->assertSame([['2027', 'Provisionales']], array_values(array_unique(array_map(static fn (array $row): array => array_slice($row, 0, 2), $added), SORT_REGULAR)));
        $this->assertSame([
            ['Cuenta de resultados', 'Subvenciones, donaciones y legados imputados al excedente del ejercicio', '', 'Importe de 2026', '1000,00'],
            ['Cuenta de resultados', 'Ayudas no monetarias', '', 'Importe', '0,00'], ['Cuenta de resultados', 'Ayudas no monetarias', '', 'Importe de 2026', '-50,00'],
            ['Cuenta de resultados', 'Otros gastos de la actividad', '', 'Importe de 2026', '-390,00'], ['Cuenta de resultados', 'Excedente del ejercicio', '', 'Importe de 2026', '560,00'],
            ['Balance', 'En caja o en el banco', '', 'Importe', '1020,00'], ['Balance', 'En caja o en el banco', '', 'Importe de 2026', '710,00'],
            ['Balance', 'Fianzas entregadas', '', 'Importe', '0,00'], ['Balance', 'Fianzas entregadas', '', 'Importe de 2026', '40,00'],
            ['Balance', 'Total de lo que se tiene', '', 'Importe de 2026', '750,00'],
            ['Balance', 'Préstamos por devolver', '', 'Importe de 2026', '0,00'],
            ['Balance', 'Pendiente de pago', '', 'Importe', '115,00'], ['Balance', 'Pendiente de pago', '', 'Importe de 2026', '90,00'],
            ['Balance', 'Total de lo que se debe', '', 'Importe de 2026', '90,00'],
            ['Balance', 'Fondo social inicial', '', 'Importe de 2026', '100,00'], ['Balance', 'Excedentes de ejercicios anteriores', '', 'Importe de 2026', '0,00'],
            ['Balance', 'Excedente del ejercicio', '', 'Importe de 2026', '560,00'], ['Balance', 'Patrimonio neto', '', 'Importe de 2026', '660,00'],
        ], array_map(static fn (array $row): array => array_slice($row, 2), $added));
    }

    /**
     * Only one that is all of its section goes without saying: next to another one it would be missed
     */
    public function test_an_account_called_as_its_section_is_told_next_to_the_others(): void
    {
        $this->approved($this->before);
        DB::table('treasury_accounts')->where('name', 'Banco')->update(['name' => 'En caja o en el banco']);

        $this->assertSame(
            [['En caja o en el banco', '1.020,00 €', '710,00 €'], ['En caja o en el banco', '920,00 €', ''], ['Bote', '100,00 €', '']],
            array_slice($this->table('2. Balance'), 1, 3),
        );
    }

    /**
     * Its row is already among those of always, so it is not told twice either
     */
    public function test_an_account_called_as_its_section_and_alone_in_it_is_told_once(): void
    {
        $this->approved($this->before);
        DB::table('treasury_entries')->where('kind', EntryKind::Transfer->value)->delete();
        DB::table('treasury_accounts')->where('name', 'Banco')->update(['name' => 'En caja o en el banco']);

        $this->assertSame(
            [['En caja o en el banco', '1.020,00 €', '710,00 €'], ['Fianzas entregadas', '0,00 €', '40,00 €']],
            array_slice($this->table('2. Balance'), 1, 2),
        );
        $this->assertSame(['1020,00', '710,00'], array_column(array_values(array_filter(
            $this->csvRows($this->csv()),
            static fn (array $row): bool => array_slice($row, 2, 2) === ['Balance', 'En caja o en el banco'],
        )), 6));
    }

    /**
     * In euros. 2026: 1.000 given, 300 of rent, 50 of prizes, 90 left to be paid and 40 left as a deposit.
     * 2027: 400 given, 200 of rent, 25 left to be paid, 70 lent, the deposit back and 100 taken to the cash box.
     */
    private function twoYears(): void
    {
        $this->before = $this->firstYear();
        $this->year = app(FiscalYearServiceInterface::class)->openNext(null);
        $deposit = $this->anEquityCategory('Fianza del local', EquityKind::Deposit)->id;
        $this->anEntry(EntryKind::Income, 100_000);
        $this->anEntry(cents: 30_000);
        $this->anEntry(cents: 5_000, categoryId: $this->usual('Premios en especie'));
        $this->anEntry(EntryKind::Equity, 4_000, categoryId: $deposit, movement: EquityMovement::DepositGiven);
        $this->aPending($this->before);

        $this->anEntry(EntryKind::Income, 40_000, '2027-03-01');
        $this->anEntry(cents: 20_000, on: '2027-03-01');
        $this->anEntry(EntryKind::Equity, 7_000, '2027-03-01', categoryId: $this->anEquityCategory('Préstamo de Ana', EquityKind::Loan)->id, movement: EquityMovement::LoanReceived);
        $this->anEntry(EntryKind::Equity, 4_000, '2027-03-02', categoryId: $deposit, movement: EquityMovement::DepositRecovered);
        $this->anEntry(EntryKind::Transfer, 10_000, '2027-03-03', toAccountId: $this->anAccount('Bote', AccountType::Cash)->id);
        $this->aPending($this->year, PendingDirection::Payable, 2_500);
    }

    /**
     * The rows of the table under a heading of the sheet, as they read
     *
     * @return list<list<string>>
     */
    private function table(string $heading): array
    {
        $html = explode('<h2>'.$heading.'</h2>', (string) $this->sheet()->getContent(), 2)[1] ?? $this->fail('There is no '.$heading);
        preg_match_all('#<tr.*?</tr>#s', explode('</table>', $html, 2)[0], $rows);

        return array_map(static function (string $row): array {
            preg_match_all('#<t[hd][^>]*>(.*?)</t[hd]>#s', $row, $cells);

            return array_map(static fn (string $cell): string => trim(html_entity_decode(strip_tags($cell), ENT_QUOTES | ENT_HTML5)), $cells[1]);
        }, $rows[0]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function sheet(): TestResponse
    {
        return $this->get(FiscalYearResource::getUrl('accounts-sheet', ['record' => $this->year->id]));
    }

    /**
     * @return array<string, list<list<mixed>>>
     */
    private function book(): array
    {
        return $this->workbook($this->export(Livewire::test(ViewClosing::class, ['record' => $this->year->id]), ExportAction::XLSX));
    }

    private function csv(): string
    {
        return $this->export(Livewire::test(ViewClosing::class, ['record' => $this->year->id]), ExportAction::CSV);
    }
}
