<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature\Filament;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Impersonation\ReadOnlyActions;
use DateTimeImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\GrantAccountDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\GrantNotice;
use Modules\Treasury\Domain\Enums\GrantShareKind;
use Modules\Treasury\Domain\Enums\GrantStatus;
use Modules\Treasury\Domain\Repositories\ActivityRepositoryInterface;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\GrantShareList;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Filament\Resources\TreasuryActivityResource;
use Modules\Treasury\Filament\Resources\TreasuryEntryResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\PrintGrantAccount;
use Modules\Treasury\Filament\Resources\TreasuryGrantResource\Pages\ViewTreasuryGrant;
use Modules\Treasury\Filament\Support\ExportAction;
use Modules\Treasury\Filament\Support\GrantAccountActions;
use Modules\Treasury\Filament\Support\GrantAccountTexts;
use Modules\Treasury\Infrastructure\Export\ExportFailedException;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\ActsWithTreasuryPermissions;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsExports;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use RuntimeException;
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
    use ReadsExports;
    use StoresVoucherFiles;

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
            ->assertSeeInOrder(['Premios de más de 250 €', 'Trofeo de cristal, del 01/03/2026 (350,00 €)']);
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
                'Relación de gastos', 'Premios en especie', 'Trofeos García', 'Trofeos', 'F-1', '20/02/2026', 'NIF: B12345674', '01/03/2026', '300,00 €', '200,00 €',
                'Publicidad e imprenta', 'Sin indicar', 'Carteles', 'Sin justificante', 'Total', '350,00 €', '200,00 €',
                'Desviaciones', 'Premios en especie', '250,00 €', '300,00 €', '+50,00 €',
                'Otros ingresos', 'Diputación · Cultura', '1.000,00 €', '0,00 €', 'Donaciones', '70,00 €',
                'Cobros, remanente y reintegro', 'Primer pago', '500,00 €', 'Devolución', '10,00 €', 'Remanente', '290,00 €',
                'Firma de la tesorería', 'Vº Bº de la presidencia',
            ])
            // A total at the foot of the table is not repeated on every page
            ->assertSee('tfoot { display: table-row-group; }', false);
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
        $this->assertSame('Cuenta justificativa Ayuntamiento · 2026/14', $this->titleOf((string) base64_decode((string) data_get($page->__get('effects'), 'download.content'), true)));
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
        $this->assertSame(['Partida', 'Proveedor', 'Documento', 'Fecha de emisión', 'NIF', 'Fecha de pago', 'Concepto', 'Importe', 'Coste de la actividad', 'Imputado'], $sheets['Gastos'][0]);
        $this->assertSame(['Premios en especie', 'Trofeos García', 'F-1', '20/02/2026', 'B12345674', '2026-03-01', 'Trofeos', 300, 300, 200], $sheets['Gastos'][1]);
        $this->assertSame("'=HYPERLINK(\"https://example.com\")", $sheets['Gastos'][2][6]);
        $this->assertSame(['Total', '', '', '', '', '', '', '', 360.5, 200], $sheets['Gastos'][4]);
        $this->assertContains(['Premios en especie', 250, 310.5, 60.5], $sheets['Desviaciones']);
        $this->assertSame([['Procedencia', 'Concedido', 'Cobrado', 'Reintegrado'], ['Diputación · Cultura', 1000, 0, 0], ['Donaciones', '', 70, ''], ['Total', 1000, 70, 0]], $sheets['Otros ingresos']);
        $this->assertSame([['Pendiente de cobro', '', '', 500], ['Remanente', '', '', 290]], [$sheets['Cobros y reintegros'][4], $sheets['Cobros y reintegros'][7]]);
    }

    public function test_what_there_is_not_is_said_in_the_workbook_too(): void
    {
        $grant = $this->aGrant();
        $sheets = $this->read($grant);
        $this->assertSame([[['La actividad no tiene gastos.']], [['La actividad no tiene otros ingresos.']]], [$sheets['Gastos'], $sheets['Otros ingresos']]);

        $this->anEntry(EntryKind::Income, 2_500, categoryId: $this->usual('Subvenciones de la actividad'), activityId: $grant->activityId);
        $unshared = 'En la actividad hay además 25,00 € cobrados de subvenciones sin imputar a ninguna. No están en esta cuenta.';
        $this->assertSame([$unshared], array_last($this->read($grant)['Cobros y reintegros']));
        $this->sheet($grant)->assertSee($unshared);
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertSee('Cobros de subvenciones sin imputar');
    }

    public function test_the_details_of_each_document_stay_together(): void
    {
        $grant = $this->aGrant();
        $voucher = static fn (?string $number, ?string $day, ?string $taxId): Voucher => new Voucher(null, 'https://example.com/f.pdf', $number, $day === null ? null : new DateTimeImmutable($day), $taxId);
        $this->spent($grant, 1_000, 1_000, 'Material', [$voucher('F-1', null, 'B12345674'), $voucher(null, '2026-02-20', 'B12345674'), $voucher('F-3', '2026-02-20', null)]);

        $this->assertSame(["F-1\nSin indicar\nF-3", "Sin indicar\n20/02/2026\n20/02/2026", "B12345674\nB12345674\nSin indicar"], array_slice($this->read($grant)['Gastos'][1], 2, 3));
        $this->sheet($grant)->assertSeeInOrder(['Material', 'F-1', 'Sin fecha', 'NIF: B12345674', 'Sin indicar', '20/02/2026', 'NIF: B12345674', 'F-3', '20/02/2026', 'NIF: Sin indicar']);
    }

    /**
     * Without a link nor a number it is still a document, and where its file is goes nowhere
     */
    public function test_a_document_that_is_only_a_file_is_told_as_the_others(): void
    {
        $grant = $this->aGrant();
        $this->spent($grant, 1_000, 1_000, 'Material', [new Voucher(null, null, file: $this->aFile()), new Voucher(null, null, 'F-7', file: $this->aFile())]);

        $sheets = $this->read($grant);
        $this->assertSame(["Sin indicar\nF-7", "Sin indicar\nSin indicar", "Sin indicar\nSin indicar"], array_slice($sheets['Gastos'][1], 2, 3));
        $page = $this->sheet($grant)->assertOk()->assertSeeInOrder(['Material', 'Sin indicar', 'Sin fecha', 'F-7'])->assertDontSee('Sin justificante');
        $this->assertStringNotContainsString('treasury/vouchers', $page->getContent().json_encode($sheets, JSON_UNESCAPED_SLASHES));
    }

    public function test_a_reversal_is_told_as_one(): void
    {
        $this->travelTo('2027-06-15 10:00:00');
        $grant = $this->aGrant();
        $entry = $this->spent($grant, 1_000, 1_000, 'Material', []);
        $first = app(FiscalYearRepositoryInterface::class)->find($entry->fiscalYearId) ?? $this->fail();
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved($first);
        $this->reverse($entry->id, new ReversalDataDTO(new DateTimeImmutable('2027-03-01'), Money::fromCents(400), 'Una parte', 'Devuelto'));

        $rows = array_column($this->read($grant)['Gastos'], 2, 6);
        $this->assertSame(['Sin justificante', 'Contraasiento'], [$rows['Material'], $rows['Una parte']]);
        $this->sheet($grant)->assertSeeInOrder(['Material', 'Sin justificante', 'Una parte', 'Contraasiento']);
        // What is told of it says what is left
        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])->assertSee('Material, del 01/03/2026 (6,00 €)');
    }

    /** To say that there was none would be to say that nobody asked for it */
    public function test_a_voucher_that_went_at_the_end_of_its_period_is_told_as_one(): void
    {
        $grant = $this->aGrant();
        $entry = $this->spent($grant, 1_000, 1_000, 'Material', []);
        $silent = $this->spent($grant, 1_000, 1_000, 'Sellos', []);
        TreasuryEntryModel::query()->whereKey($entry->id)->update(['forgotten_at' => now(), 'forgotten_vouchers' => 2]);
        TreasuryEntryModel::query()->whereKey($silent->id)->update(['forgotten_at' => now(), 'forgotten_vouchers' => 0]);

        $rows = array_column($this->read($grant)['Gastos'], 2, 6);
        $this->assertSame(['Justificante borrado al acabar su plazo', 'Sin justificante'], [$rows['Material'], $rows['Sellos']]);
        $this->sheet($grant)->assertSeeInOrder(['Sin indicar o borrado al acabar su plazo', 'Material', 'Justificante borrado al acabar su plazo', 'Sellos', 'Sin justificante']);
    }

    public function test_the_open_sheet_stops_once_the_permission_is_gone(): void
    {
        $grant = $this->aGrant();
        $page = Livewire::test(PrintGrantAccount::class, ['record' => $grant->id])->assertOk();

        $this->actingAs($this->userWith(TreasuryPermissions::MANAGE));
        $page->call('$refresh')->assertForbidden();
    }

    public function test_the_sheet_says_that_somebody_is_impersonating(): void
    {
        $grant = $this->aGrant();
        $this->sheet($grant)->assertDontSee('Estás impersonando');

        $target = $this->userWith(TreasuryPermissions::VIEW_ANY);
        $target->forceFill(['display_name' => 'Marta'])->save();
        $context = $this->createStub(ImpersonationContextInterface::class);
        $context->method('isActive')->willReturn(true);
        $context->method('target')->willReturn($target);
        $context->method('mode')->willReturn(ImpersonationMode::ReadOnly);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        Livewire::test(PrintGrantAccount::class, ['record' => $grant->id])->assertSee('Estás impersonando a Marta (solo mirar).');
    }

    public function test_a_workbook_that_cannot_be_written_is_told_and_reported(): void
    {
        Exceptions::fake();
        $grant = $this->aGrant();
        $this->app->bind(XlsxWorkbook::class, static fn () => throw new RuntimeException('Not written'));

        Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id])
            ->callAction(GrantAccountActions::XLSX)
            ->assertNotified('No se ha podido crear el fichero. Vuelve a intentarlo.');
        Exceptions::assertReported(ExportFailedException::class);
    }

    public function test_an_account_that_cannot_be_read_is_told_and_reported(): void
    {
        Exceptions::fake();
        $grant = $this->aGrant();
        $page = Livewire::test(ViewTreasuryGrant::class, ['record' => $grant->id]);
        // Only for the export: the page itself reads the account again to show its notices
        $this->app->instance(GrantAccountInterface::class, new readonly class(app(GrantAccountInterface::class)) implements GrantAccountInterface
        {
            public function __construct(private GrantAccountInterface $accounts) {}

            public function of(string $grantId): GrantAccountDTO
            {
                return array_any(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn (array $frame): bool => ($frame['class'] ?? null) === ExportAction::class)
                    ? throw new RuntimeException('Not read')
                    : $this->accounts->of($grantId);
            }
        });

        $page->callAction(GrantAccountActions::XLSX)->assertNotified('No se ha podido crear el fichero. Vuelve a intentarlo.');
        Exceptions::assertReported(ExportFailedException::class);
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
        return $this->workbook(app(XlsxWorkbook::class)->bytes(GrantAccountTexts::sheets(app(GrantAccountInterface::class)->of($grant->id)), 'Cuenta justificativa'));
    }
}
