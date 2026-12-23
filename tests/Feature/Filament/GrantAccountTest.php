<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Filament\Impersonation\ReadOnlyActions;
use DateTimeImmutable;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantNotice;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ViewTreasuryGrant;
use Modules\Treasury\Filament\Support\GrantAccountActions;
use Modules\Treasury\Filament\Support\GrantAccountTexts;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What is told about a grant on its page, and its account: on paper and as a workbook
 */
final class GrantAccountTest extends ModuleTestCase
{
    use ActsWithTreasuryPermissions;
    use CreatesTreasury;
    use InteractsWithModulePanel;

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

    public function test_every_notice_has_its_text(): void
    {
        foreach (['es', 'en'] as $locale) {
            foreach (GrantNotice::cases() as $notice) {
                foreach (['title', 'text'] as $part) {
                    $this->assertTrue(app('translator')->hasForLocale('treasury::messages.grants.notices.kinds.'.$notice->value.'.'.$part, $locale), $locale.' '.$notice->value);
                }
            }
        }
    }

    public function test_its_page_tells_what_to_look_at_and_leads_to_each_entry(): void
    {
        $grant = $this->aGrant();
        $entries = array_map(fn (int $number): Entry => $this->spent($grant, 60_000, 60_000, 'Trofeo '.$number, []), range(1, 6));

        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])
            ->assertSee(['No tiene plazo de justificación', 'Hay más gasto imputado que lo concedido', 'Imputado: 3.600,00 €. Concedido: 1.000,00 €.', 'Gastos con datos por completar', 'Trofeo 5, del 01/03/2026 (600,00 €)', 'Y otro más'])
            ->assertSee(TreasuryEntryResource::getUrl('view', ['record' => $entries[0]->id]))
            ->assertDontSee('Trofeo 6, del');

        $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Closed));
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertDontSee('No tiene plazo de justificación');
    }

    public function test_a_big_prize_is_told_with_its_whole_amount(): void
    {
        $grant = $this->aGrant();
        $this->spent($grant, 35_000, 20_000, 'Trofeo de cristal', []);

        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])
            ->assertSeeInOrder(['Premios de más de 300 €', 'Trofeo de cristal, del 01/03/2026 (350,00 €)']);
    }

    public function test_the_sheet_has_the_four_parts_the_regulation_asks_for(): void
    {
        $grant = $this->aWholeGrant();

        $this->sheet($grant)
            ->assertOk()
            ->assertSee(app(SiteBrandingServiceInterface::class)->siteName())
            ->assertSeeInOrder([
                'Cuenta justificativa simplificada', 'Ayuntamiento', '2026/14', '1.000,00 €', '01/02/2026',
                'Memoria de actuación', 'Se hicieron las jornadas.', 'Vinieron 180 personas.',
                'Relación de gastos', 'Premios en especie', 'Trofeos García', 'NIF: B12345674', 'Trofeos', 'F-1', '20/02/2026', '01/03/2026', '300,00 €', '200,00 €',
                'Publicidad e imprenta', 'Sin indicar', 'Carteles', 'Sin justificante', 'Total', '350,00 €', '200,00 €',
                'Desviaciones', 'Premios en especie', '250,00 €', '300,00 €', '+50,00 €',
                'Otros ingresos', 'Diputación · Cultura', '1.000,00 €', '0,00 €', 'Donaciones', '70,00 €',
                'Cobros, remanente y reintegro', 'Primer pago', '500,00 €', 'Devolución', '10,00 €', 'Remanente', '290,00 €',
                'Firma de la tesorería', 'Vº Bº de la presidencia',
            ])
            ->assertSee('@media print', false);
    }

    public function test_the_sheet_says_what_there_is_not(): void
    {
        $this->sheet($this->aGrant())->assertOk()->assertSee(['Sin memoria de actuación.', 'La actividad no tiene gastos.', 'La actividad no tiene presupuesto fijado', 'La actividad no tiene otros ingresos.']);
    }

    public function test_only_whoever_sees_the_treasury_prints_and_exports_it(): void
    {
        $grant = $this->aGrant();
        $requested = $this->aGrant($grant->activityId, GrantStatus::Requested, '2026/99');
        $this->sheet($requested)->assertNotFound();
        Livewire::test(ViewTreasuryGrant::class, ['record' => $requested->id])->assertActionHidden(GrantAccountActions::PRINT)->assertActionHidden(GrantAccountActions::XLSX);
        $this->get(TreasuryGrantResource::getUrl('account', ['record' => 'nada']))->assertNotFound();

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $this->sheet($grant)->assertForbidden();
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertActionHidden(GrantAccountActions::XLSX);
    }

    public function test_it_is_downloaded_as_a_workbook(): void
    {
        $grant = $this->aWholeGrant();

        $page = Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])
            ->assertActionHasUrl(GrantAccountActions::PRINT, TreasuryGrantResource::getUrl('account', ['record' => $grant->id]))
            ->callAction(GrantAccountActions::XLSX)
            ->assertFileDownloaded('cuenta-justificativa-ayuntamiento-202614.xlsx');
        foreach ([GrantAccountActions::PRINT, GrantAccountActions::XLSX] as $name) {
            $this->assertTrue(ReadOnlyActions::allows($page->instance()->getAction($name) ?? $this->fail($name)));
        }
    }

    public function test_the_workbook_keeps_amounts_and_days_and_runs_nothing(): void
    {
        $grant = $this->aWholeGrant();
        $this->spent($grant, 1_050, 0, '=HYPERLINK("https://example.com")', []);

        $sheets = $this->read($grant);

        $this->assertSame(['Subvención', 'Memoria', 'Gastos', 'Desviaciones', 'Otros ingresos', 'Cobros y reintegros'], array_keys($sheets));
        $this->assertSame([['Se hicieron las jornadas.'], ['Vinieron 180 personas.']], $sheets['Memoria']);
        $this->assertSame(['Partida', 'Proveedor', 'NIF', 'Documento y emisión', 'Fecha de emisión', 'Fecha de pago', 'Concepto', 'Importe', 'Coste de la actividad', 'Imputado'], $sheets['Gastos'][0]);
        $this->assertSame(['Premios en especie', 'Trofeos García', 'B12345674', 'F-1', '20/02/2026', '2026-03-01', 'Trofeos', 300, 300, 200], $sheets['Gastos'][1]);
        $this->assertSame("'=HYPERLINK(\"https://example.com\")", $sheets['Gastos'][2][6]);
        $this->assertSame(['Total', '', '', '', '', '', '', '', 360.5, 200], $sheets['Gastos'][4]);
        $this->assertContains(['Premios en especie', 250, 310.5, 60.5], $sheets['Desviaciones']);
        $this->assertSame(['Diputación · Cultura', 1000, 0], $sheets['Otros ingresos'][1]);
        $this->assertSame(['Remanente', '', '', 290], $sheets['Cobros y reintegros'][6]);
    }

    /**
     * Of 1.000 €: 500 € in, 200 € of 350 € spent on it and 10 € given back
     */
    private function aWholeGrant(): Grant
    {
        $grant = $this->aGrant();
        $grant = $this->editGrant($grant->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['report' => "Se hicieron las jornadas.\n\nVinieron 180 personas."]));
        $other = $this->aGrant($grant->activityId, reference: 'Cultura');
        $this->editGrant($other->id, $this->grantData($grant->activityId, GrantStatus::Granted, ['granter' => 'Diputación', 'reference' => 'Cultura']));
        $this->anEntry(EntryKind::Income, 50_000, '2026-02-10', categoryId: $this->usual('Subvenciones de la actividad'), concept: 'Primer pago', activityId: $grant->activityId, grants: [$this->share($grant, GrantShareKind::Received, 50_000)]);
        $this->anEntry(EntryKind::Income, 7_000, activityId: $grant->activityId);
        $this->spent($grant, 30_000, 20_000, 'Trofeos', [new Voucher(null, 'https://example.com/f.pdf', 'F-1', new DateTimeImmutable('2026-02-20'), 'B12345674')], 'Trofeos García');
        $this->anEntry(cents: 5_000, categoryId: $this->usual('Publicidad e imprenta'), concept: 'Carteles', activityId: $grant->activityId);
        $this->anEntry(cents: 1_000, on: '2026-06-01', concept: 'Devolución', grants: [$this->share($grant, GrantShareKind::Repaid, 1_000)]);
        $this->aDraft(BudgetOwner::activity($grant->activityId), ['Premios en especie' => 25_000]);
        $this->fixBudget(app(ActivityRepositoryInterface::class)->find($grant->activityId) ?? $this->fail());

        return $grant;
    }

    /**
     * @param  list<Voucher>  $vouchers
     */
    private function spent(Grant $grant, int $cents, int $shared, string $concept, array $vouchers, ?string $creditor = null): Entry
    {
        $data = $this->entryData(cents: $cents, categoryId: $this->usual('Premios en especie'), concept: $concept, counterparty: $creditor, activityId: $grant->activityId);

        return app(EntryServiceInterface::class)->create(new EntryDataDTO(...[...get_object_vars($data), 'grants' => new GrantShareList($shared === 0 ? [] : [$this->share($grant, GrantShareKind::Spent, $shared)])]), new VoucherList($vouchers), null);
    }

    /**
     * @return TestResponse<Response>
     */
    private function sheet(Grant $grant): TestResponse
    {
        return $this->get(TreasuryGrantResource::getUrl('account', ['record' => $grant->id]));
    }

    /**
     * The workbook as somebody opens it
     *
     * @return array<string, list<list<mixed>>>
     */
    private function read(Grant $grant): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'treasury-test-');
        file_put_contents($path, app(XlsxWorkbook::class)->bytes(GrantAccountTexts::sheets(app(GrantAccountInterface::class)->of($grant->id))));
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = array_map(function (Cell $cell): mixed {
                    $this->assertNotInstanceOf(FormulaCell::class, $cell);
                    $value = $cell->getValue();

                    return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
                }, array_values($row->getCells()));
            }
        }
        $reader->close();
        unlink($path);

        return $sheets;
    }
}
