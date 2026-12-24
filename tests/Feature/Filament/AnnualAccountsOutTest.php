<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Impersonation\ReadOnlyActions;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\Services\ClosingServiceInterface;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EquityKind;
use Modules\Treasury\Domain\Enums\EquityMovement;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Filament\Resources\FiscalYearResource;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\PrintAnnualAccounts;
use Modules\Treasury\Filament\Resources\FiscalYearResource\Pages\ViewClosing;
use Modules\Treasury\Filament\Resources\TreasuryAccountResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryPendingResource;
use Modules\Treasury\Filament\Resources\TreasuryStatementLineResource;
use Modules\Treasury\Filament\Support\ClosingExport;
use Modules\Treasury\Filament\Support\ExportAction;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsExports;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The annual accounts out of the panel: on the sheet to print, as a workbook and as CSV
 */
final class AnnualAccountsOutTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsExports;

    /** What nobody is told out of the panel but in the workbook */
    private const string NAMED = 'Factura de Marta Ejemplo';

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([FiscalYearResource::class, TreasuryAccountResource::class, TreasuryActivityResource::class, TreasuryBudgetResource::class, TreasuryEntryResource::class, TreasuryGrantResource::class, TreasuryPendingResource::class, TreasuryStatementLineResource::class]);
        app(SettingsServiceInterface::class)->set('guild_name', 'Asociación de ejemplo');
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $this->year = $this->firstYear();
    }

    public function test_the_sheet_tells_the_accounts_with_every_figure_and_no_concept(): void
    {
        $this->aWholeYear();

        // 1.000 € of the pocket, less 300 € of rent, 90 € and 25 € still to be paid; 200 € of the grant
        $this->sheet()->assertOk()->assertSeeInOrder([
            'Asociación de ejemplo', 'Cuentas anuales del ejercicio 2026', 'Cuentas provisionales.', 'Del 01/01/2026 al 31/12/2026', 'Provisionales, con el ejercicio abierto',
            '1. Cuenta de resultados',
            'Subvenciones, donaciones y legados imputados al excedente del ejercicio', '1.200,00 €', 'Donaciones', '1.000,00 €', 'Subvenciones de la actividad', '200,00 €',
            'Ayudas no monetarias', '-200,00 €', 'Premios en especie', '-200,00 €',
            'Otros gastos de la actividad', '-415,00 €', 'Alquiler del local', '-300,00 €', 'Suministros', '-115,00 €',
            'Excedente del ejercicio', '585,00 €',
            '2. Balance', 'Banco', '1.370,00 €', 'Total de lo que se tiene', '1.370,00 €',
            'Préstamos por devolver', '70,00 €', 'Pendiente de pago, de 2026', '115,00 €', 'Subvenciones cobradas y sin gastar', '500,00 €', 'Total de lo que se debe', '685,00 €',
            'Fondo social inicial', '100,00 €', 'Excedentes de ejercicios anteriores', '0,00 €', 'Excedente del ejercicio', '585,00 €', 'Patrimonio neto', '685,00 €',
            '3. Liquidación del presupuesto', 'Versión 1, aprobada en la asamblea del 14/03/2026 (Acta 1/2026)', 'Donaciones', '500,00 €', '1.000,00 €', '+500,00 €',
            '4. Actividades', 'Jornadas de prueba', '200,00 €', '200,00 €', '0,00 €',
            '5. Subvenciones', 'Ayuntamiento · 2026/14', 'Queda sin gastar 500,00 €', '700,00 €', '200,00 €', '0,00 €', '200,00 €',
            '6. Memoria', 'Un año tranquilo.', 'Valor del inventario: 2.345,00 € (Inventario a 31/12/2026).',
        ])->assertDontSee([self::NAMED, 'Luz de diciembre', 'Préstamo de Ana', 'Firma de la secretaría', 'treasury::']);
    }

    public function test_how_they_stand_is_always_said_and_only_what_is_final_is_signed(): void
    {
        $this->sheet()->assertSee(['PROVISIONAL', 'Provisionales'])->assertDontSee('Vº Bº de la presidencia');

        $this->closed($this->year);
        $this->sheet()->assertSee(['Cerradas, pendientes de que las apruebe la asamblea', 'Cerradas el', '01/01/2027', 'Firma de la secretaría', 'Vº Bº de la presidencia'])
            ->assertDontSee(['PROVISIONAL', 'Fecha de la asamblea']);

        TreasuryFiscalYearModel::query()->update(['outdated_since' => now()]);
        $this->sheet()->assertSee(['Cerradas y desfasadas', 'El libro ha cambiado después de cerrar el ejercicio.'])->assertDontSee('Vº Bº de la presidencia');
        TreasuryFiscalYearModel::query()->update(['outdated_since' => null]);

        $this->approveYear($this->year->id);
        $this->sheet()->assertSeeInOrder(['Aprobadas por la asamblea', 'Fecha de la asamblea', '01/01/2027', 'Acta', 'Acta 2/2027', 'Firma de la secretaría', 'Vº Bº de la presidencia']);
    }

    /**
     * What is printed is what was approved, whatever is called otherwise since then
     */
    public function test_a_closed_year_is_told_from_its_copy(): void
    {
        $this->aWholeYear();
        $this->approved($this->year);
        TreasuryCategoryModel::query()->where('name', 'Alquiler del local')->update(['name' => 'Otro nombre']);
        DB::table('treasury_entries')->update(['effect_cents' => 1, 'amount_cents' => 1]);

        $this->sheet()->assertSee(['Alquiler del local', '-300,00 €', '585,00 €'])->assertDontSee('Otro nombre');
        $this->assertContains(['Alquiler del local', 'Gasto', 'Otros gastos de la actividad', 300, 0, 300], $this->book()['Resultado por partidas']);
    }

    public function test_nothing_is_worked_out_in_the_place_of_a_copy_that_cannot_be_read(): void
    {
        $this->aWholeYear();
        $this->closed($this->year);
        TreasuryAnnualAccountsModel::query()->update(['figures' => '{}']);

        $this->sheet()->assertOk()->assertSee('No se puede leer la copia de las cuentas')->assertDontSee(['€', 'window.print()', 'Vº Bº de la presidencia']);
        Livewire::test(ViewClosing::class, ['record' => $this->year->id])->assertActionHidden(ClosingExport::PRINT)->assertActionHidden(ExportAction::NAME);
    }

    public function test_the_workbook_has_a_sheet_for_each_part_and_the_concepts_apart(): void
    {
        $this->aWholeYear();

        $book = $this->book();

        $this->assertSame(['Datos', 'Resultado por partidas', 'Cuenta de resultados', 'Balance', 'Presupuesto', 'Actividades', 'Subvenciones', 'Comprobaciones de saldo', 'Detalle del balance', 'Memoria'], array_keys($book));
        $this->assertSame([
            ['Asociación', 'Asociación de ejemplo'], ['Descargado el', '2026-06-15'], ['Ejercicio', '2026'], ['Período', 'Del 01/01/2026 al 31/12/2026'],
            ['Estado', 'Provisionales, con el ejercicio abierto'], ['Presupuesto', 'Versión 1, aprobada en la asamblea del 14/03/2026 (Acta 1/2026)'],
        ], $book['Datos']);
        $this->assertContains(['Suministros', 'Gasto', 'Otros gastos de la actividad', 0, 115, 115], $book['Resultado por partidas']);
        $this->assertSame(['Excedente del ejercicio', 585], array_last($book['Cuenta de resultados']));
        $this->assertSame([
            ['Apartado', 'Importe'], ['Banco', 1370], ['Total de lo que se tiene', 1370], ['Préstamos por devolver', 70], ['Pendiente de pago, de 2026', 115],
            ['Subvenciones cobradas y sin gastar', 500], ['Total de lo que se debe', 685], ['Fondo social inicial', 100], ['Excedentes de ejercicios anteriores', 0],
            ['Excedente del ejercicio', 585], ['Patrimonio neto', 685],
        ], $book['Balance']);
        $this->assertContains(['Donaciones', 500, 1000, 500], $book['Presupuesto']);
        $this->assertSame(['Jornadas de prueba', 200, 200, 0], $book['Actividades'][1]);
        $this->assertSame(['Ayuntamiento · 2026/14', 'Jornadas de prueba', 'Concedida', 1000, 700, 200, 0, 200, '', 500], $book['Subvenciones'][1]);
        $this->assertContains(['Pendiente de pago', self::NAMED, '2026', 25], $book['Detalle del balance']);
        $this->assertSame([['Un año tranquilo.'], ['Valor del inventario', 2345, 'Inventario a 31/12/2026']], $book['Memoria']);

        unset($book['Detalle del balance']);
        $this->assertStringNotContainsString('Marta', (string) json_encode($book));
    }

    public function test_the_csv_has_a_figure_in_each_row_and_no_concept(): void
    {
        $this->aWholeYear();
        $page = Livewire::test(ViewClosing::class, ['record' => $this->year->id]);

        $bytes = $this->export($page, ExportAction::CSV);
        $page->assertFileDownloaded('cuentas-2026-provisionales.csv');
        $rows = $this->csvRows($bytes);

        $this->assertSame(['Apartado', 'Concepto', 'Cifra', 'Importe'], $rows[0]);
        $this->assertSame(['Resultado por partidas', 'Donaciones', 'Libro', '1000,00'], $rows[1]);
        $this->assertContains(['Balance', 'Pendiente de pago, de 2026', 'Importe', '115,00'], $rows);
        $this->assertContains(['Balance', 'Patrimonio neto', 'Importe', '685,00'], $rows);
        $this->assertContains(['Cuenta de resultados', 'Otros gastos de la actividad', 'Importe', '-415,00'], $rows);
        foreach ([self::NAMED, 'Luz de diciembre', 'Préstamo de Ana', 'Un año tranquilo'] as $text) {
            $this->assertStringNotContainsString($text, $bytes);
        }

        $this->closed($this->year);
        $page = Livewire::test(ViewClosing::class, ['record' => $this->year->id]);
        $this->export($page, ExportAction::XLSX);
        $page->assertFileDownloaded('cuentas-2026-sin-aprobar.xlsx');
    }

    public function test_what_there_is_not_is_said(): void
    {
        $this->sheet()->assertSee(['Sin presupuesto aprobado.', 'Ninguna actividad ha tenido', 'Ninguna subvención tiene', 'Sin memoria.'])->assertDontSee('Valor del inventario');
        $this->assertSame([['Sin memoria.']], $this->book()['Memoria']);
    }

    public function test_only_with_the_permission_and_also_while_somebody_only_looks(): void
    {
        $page = Livewire::test(ViewClosing::class, ['record' => $this->year->id]);
        $page->assertActionHasUrl(ClosingExport::PRINT, $this->url());
        $instance = $page->instance();
        $this->assertInstanceOf(ViewClosing::class, $instance);
        foreach ([ClosingExport::PRINT, ExportAction::NAME] as $name) {
            $this->assertTrue(ReadOnlyActions::allows($instance->getAction($name) ?? $this->fail($name)));
        }
        $open = Livewire::test(PrintAnnualAccounts::class, ['record' => $this->year->id])->assertOk();
        $this->get(FiscalYearResource::getUrl('accounts-sheet', ['record' => 'nada']))->assertNotFound();

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));
        $this->sheet()->assertForbidden();
        $open->call('$refresh')->assertForbidden();
        Livewire::test(ViewClosing::class, ['record' => $this->year->id])->assertActionHidden(ClosingExport::PRINT)->assertActionHidden(ExportAction::NAME);
    }

    public function test_they_come_out_while_an_administrator_only_looks(): void
    {
        $target = $this->userWith(TreasuryPermissions::VIEW_ANY);
        $this->actingAs($target);
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $target, ImpersonationMode::ReadOnly, 'log-id');

        $this->assertArrayHasKey('Balance', $this->book());
    }

    public function test_the_sheet_says_that_somebody_is_impersonating(): void
    {
        $target = $this->userWith(TreasuryPermissions::VIEW_ANY);
        $target->forceFill(['display_name' => 'Marta'])->save();
        $context = $this->createStub(ImpersonationContextInterface::class);
        $context->method('isActive')->willReturn(true);
        $context->method('target')->willReturn($target);
        $context->method('mode')->willReturn(ImpersonationMode::ReadOnly);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        Livewire::test(PrintAnnualAccounts::class, ['record' => $this->year->id])->assertSee('Estás impersonando a Marta (solo mirar).');
    }

    /**
     * The name of the site goes in the foot of every page, which is written in the style sheet
     */
    public function test_the_name_of_the_site_cannot_break_the_foot_of_the_pages(): void
    {
        app(SettingsServiceInterface::class)->set('guild_name', '</style><script>alert(1)</script>');

        $this->sheet()->assertDontSee('</style><script>', false)->assertSee('content: "\3C \2F style\3E \3C script\3E alert(1)', false);
    }

    /**
     * In euros: 1.000 given, 300 of rent, 90 and 25 left to be paid, 70 lent, and a grant with 700 in and 200 spent
     */
    private function aWholeYear(): void
    {
        $owner = BudgetOwner::fiscalYear($this->year->id);
        $this->aDraft($owner);
        $this->approveBudget($this->year);
        $grant = $this->aGrant($this->anActivity('Jornadas de prueba')->id);
        $this->anEntry(EntryKind::Income, 100_000);
        $this->anEntry(cents: 30_000);
        $this->anEntry(EntryKind::Equity, 7_000, categoryId: $this->anEquityCategory('Préstamo de Ana', EquityKind::Loan)->id, movement: EquityMovement::LoanReceived, concept: 'Préstamo');
        $this->anEntry(EntryKind::Income, 70_000, categoryId: $this->usual('Subvenciones de la actividad'), activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Received, 70_000)]);
        $this->anEntry(cents: 20_000, categoryId: $this->usual('Premios en especie'), activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Spent, 20_000)]);
        $this->aPending($this->year);
        $this->aPending($this->year, PendingDirection::Payable, 2_500, self::NAMED);
        $closings = app(ClosingServiceInterface::class);
        $closings->saveReport($this->year->id, new AnnualReport('Un año tranquilo.', Money::fromCents(234_500), 'Inventario a 31/12/2026'), $closings->show($this->year->id)->report->fingerprint(), null);
    }

    private function url(): string
    {
        return FiscalYearResource::getUrl('accounts-sheet', ['record' => $this->year->id]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function sheet(): TestResponse
    {
        return $this->get($this->url());
    }

    /**
     * @return array<string, list<list<mixed>>>
     */
    private function book(): array
    {
        return $this->workbook($this->export(Livewire::test(ViewClosing::class, ['record' => $this->year->id]), ExportAction::XLSX));
    }
}
