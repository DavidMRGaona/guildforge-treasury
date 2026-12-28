<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Filament\Impersonation\ReadOnlyActions;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\BudgetSource;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource\Pages\ViewTreasuryActivity;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource;
use Modules\Treasury\Filament\Resources\TreasuryBudgetResource\Pages\ViewTreasuryBudget;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Support\ExportAction;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAnnualAccountsModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsExports;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The budget of a year and of an activity as a workbook or as CSV
 */
final class BudgetExportTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;
    use ReadsExports;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    private FiscalYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->registerOnAdminPanel([TreasuryEntryResource::class, TreasuryActivityResource::class, TreasuryBudgetResource::class]);
        $this->actingAs($this->userWith(TreasuryPermissions::VIEW_ANY));
        $this->year = $this->firstYear();
    }

    public function test_the_workbook_has_the_comparison_and_every_version(): void
    {
        $owner = BudgetOwner::fiscalYear($this->year->id);
        $this->aDraft($owner);
        $this->approveBudget($this->year);
        $this->aDraft($owner, ['Donaciones' => 60_000], BudgetSource::Blank);
        $this->approveBudget($this->year, '2026-05-02', 'Acta 2/2026');
        $this->aDraft($owner, ['Donaciones' => 70_050], BudgetSource::Blank);
        $this->anEntry(EntryKind::Income, 45_000);
        $this->anEntry(cents: 1_250);
        $page = Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id]);

        $sheets = $this->workbook($this->export($page, 'xlsx'));

        $this->assertSame(['Previsto y real', 'Borrador', 'Versión 2', 'Versión 1', 'Datos'], array_keys($sheets));
        $this->assertSame([
            ['Partida', 'Tipo', 'Previsto', 'Real', 'Diferencia'],
            ['Donaciones', 'Ingreso', 600, 450, -150],
            ['Alquiler del local', 'Gasto', '', 12.5, 12.5],
            ['Ingresos', '', 600, 450, -150], ['Gastos', '', 0, 12.5, 12.5], ['Resultado', '', 600, 437.5, -162.5],
        ], $sheets['Previsto y real']);
        $this->assertSame([
            ['Partida', 'Tipo', 'Previsto'], ['Donaciones', 'Ingreso', 500], ['Alquiler del local', 'Gasto', 300],
            ['Ingresos', '', 500], ['Gastos', '', 300], ['Resultado', '', 200],
        ], $sheets['Versión 1']);
        $this->assertSame(['Donaciones', 'Ingreso', 700.5], $sheets['Borrador'][1]);
        $this->assertSame([
            ['Asociación', app(SiteBrandingServiceInterface::class)->siteName()], ['Descargado el', '2026-06-15'], ['Ejercicio', '2026'],
            ['Presupuesto', 'Versión 2, aprobada en la asamblea del 02/05/2026 (Acta 2/2026)'],
            ['Borrador', 'Borrador en preparación'],
            ['Versión 2', 'Versión 2, aprobada en la asamblea del 02/05/2026 (Acta 2/2026)'],
            ['Versión 1', 'Versión 1, aprobada en la asamblea del 14/03/2026 (Acta 1/2026)'],
        ], $sheets['Datos']);

        $this->assertSame([
            ['Partida', 'Tipo', 'Previsto', 'Real', 'Diferencia'],
            ['Donaciones', 'Ingreso', '600,00', '450,00', '-150,00'],
            ['Alquiler del local', 'Gasto', '', '12,50', '12,50'],
            ['Ingresos', '', '600,00', '450,00', '-150,00'], ['Gastos', '', '0,00', '12,50', '12,50'], ['Resultado', '', '600,00', '437,50', '-162,50'],
        ], $this->csvRows($this->export($page, 'csv')));
        $page->assertFileDownloaded('presupuesto-2026.csv');
    }

    public function test_without_a_budget_nothing_is_compared_with_zeros(): void
    {
        $this->anEntry(EntryKind::Income, 45_000);

        $sheets = $this->workbook($this->export(Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id]), 'xlsx'));

        $this->assertSame(['Previsto y real', 'Datos'], array_keys($sheets));
        $this->assertSame([['Donaciones', 'Ingreso', '', 450, ''], ['Ingresos', '', '', 450, '']], array_slice($sheets['Previsto y real'], 1, 2));
        $this->assertContains(['Presupuesto', 'Sin presupuesto aprobado'], $sheets['Datos']);
    }

    public function test_an_activity_has_its_own(): void
    {
        $activity = $this->anActivity();
        $this->aDraft(BudgetOwner::activity($activity->id));
        $this->fixBudget($activity);
        $this->anEntry(cents: 1_250, activityId: $activity->id);
        $page = Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id]);

        $bytes = $this->export($page, 'xlsx');
        $sheets = $this->workbook($bytes);

        $page->assertFileDownloaded('presupuesto-jornadas-2026.xlsx');
        $this->assertSame('Presupuesto Jornadas 2026', $this->titleOf($bytes));
        $this->assertSame(['Alquiler del local', 'Gasto', 300, 12.5, -287.5], $sheets['Previsto y real'][2]);
        $this->assertContains(['Actividad', 'Jornadas 2026'], $sheets['Datos']);
        $this->assertContains(['Versión 1', 'Versión 1, fijada'], $sheets['Datos']);
    }

    /**
     * What a year was closed with is not worked out again
     */
    public function test_a_closed_year_whose_copy_cannot_be_read_is_told(): void
    {
        $this->closed($this->year);
        TreasuryAnnualAccountsModel::query()->update(['figures' => '{}']);

        Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id])
            ->callAction(ExportAction::NAME, ['format' => 'xlsx'])
            ->assertNotified(trans('treasury::messages.closing.unreadable.title'));
    }

    public function test_only_with_the_permission_and_also_while_somebody_only_looks(): void
    {
        $activity = $this->anActivity();
        $pages = fn (): array => [Livewire::test(ViewTreasuryBudget::class, ['record' => $this->year->id]), Livewire::test(ViewTreasuryActivity::class, ['record' => $activity->id])];

        foreach ($pages() as $page) {
            $page->assertActionVisible(ExportAction::NAME);
            $instance = $page->instance();
            $this->assertInstanceOf(ViewRecord::class, $instance);
            $this->assertTrue(ReadOnlyActions::allows($instance->getAction(ExportAction::NAME) ?? $this->fail()));
        }

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE, TreasuryPermissions::CLOSE));

        foreach ($pages() as $page) {
            $page->assertActionHidden(ExportAction::NAME);
        }
    }
}
