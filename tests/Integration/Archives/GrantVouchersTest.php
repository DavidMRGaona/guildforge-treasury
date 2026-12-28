<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration\Archives;

use App\Domain\PrivateFiles\PrivateFileKind;
use DateTimeImmutable;
use Modules\Treasury\Application\DTOs\GrantVoucherDTO;
use Modules\Treasury\Application\DTOs\GrantVouchersDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\GrantFiguresInterface;
use Modules\Treasury\Domain\Entities\Grant;
use Modules\Treasury\Domain\Repositories\FiscalYearRepositoryInterface;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Infrastructure\Archives\GrantVouchers;
use Modules\Treasury\Infrastructure\Archives\VouchersSheet;
use Modules\Treasury\Infrastructure\Export\XlsxWorkbook;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryEntryModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ReadsExports;
use Modules\Treasury\Tests\Support\SpendsGrants;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What goes into the ZIP of a grant, and the list that goes with it
 */
final class GrantVouchersTest extends ModuleTestCase
{
    use CreatesTreasury;
    use ReadsExports;
    use SpendsGrants;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15 10:00:00');
        $this->firstYear();
    }

    public function test_the_files_are_named_in_the_order_of_the_account(): void
    {
        $grant = $this->aGrant();
        // By category, and in each by day
        $this->spent($grant, 1_000, concept: 'Sala', vouchers: [$this->withFile('S-1')], on: '2026-02-01', category: 'Suministros');
        $this->spent($grant, 1_000, concept: 'Dados', vouchers: [$this->withFile('F-2'), $this->withFile(null, PrivateFileKind::Jpeg)], on: '2026-03-14');
        $this->spent($grant, 1_000, concept: 'Dados', vouchers: [$this->withFile('F-1')], on: '2026-03-01');

        $this->assertSame([
            '001 2026-03-01 Dados F-1.pdf',
            '002 2026-03-14 Dados F-2.pdf',
            '003 2026-03-14 Dados.jpg',
            '004 2026-02-01 Sala S-1.pdf',
        ], array_map(static fn (GrantVoucherDTO $line): ?string => $line->name, $this->of($grant)->withFile()));
    }

    public function test_only_what_is_of_the_grant_goes(): void
    {
        $grant = $this->aGrant();
        $other = $this->aGrant($grant->activityId, reference: 'Otra');
        $this->spent($other, 1_000, concept: 'De otra', vouchers: [$this->withFile('O-1')]);
        $this->spent($grant, 1_000, 0, 'De ninguna', [$this->withFile('N-1')]);
        $this->spent($grant, 3_000, 2_000, 'En parte', [$this->withFile('P-1')]);

        $vouchers = $this->of($grant);

        $this->assertSame(['En parte'], array_map(static fn (GrantVoucherDTO $line): string => $line->expense->concept, $vouchers->lines));
        $this->assertSame(2_000, $vouchers->shared()->cents);
    }

    /**
     * What was undone proves nothing, and what is left adds up to what the grant has spent
     */
    public function test_what_was_reversed_does_not_go(): void
    {
        $this->travelTo('2027-06-15 10:00:00');
        $grant = $this->aGrant();
        $whole = $this->spent($grant, 1_000, concept: 'Anulado', vouchers: [$this->withFile('A-1')]);
        $part = $this->spent($grant, 1_000, concept: 'En parte', vouchers: [$this->withFile('P-1')]);
        $year = app(FiscalYearRepositoryInterface::class)->find($whole->fiscalYearId) ?? $this->fail();
        app(FiscalYearServiceInterface::class)->openNext(null);
        $this->approved($year);
        $this->reverse($whole->id, new ReversalDataDTO(new DateTimeImmutable('2027-03-01'), Money::fromCents(1_000), 'Contra', 'Devuelto'));
        $this->reverse($part->id, new ReversalDataDTO(new DateTimeImmutable('2027-03-01'), Money::fromCents(400), 'Contra', 'Devuelto'));

        $vouchers = $this->of($grant);

        $this->assertSame(['En parte'], array_map(static fn (GrantVoucherDTO $line): string => $line->expense->concept, $vouchers->lines));
        $this->assertSame(600, $vouchers->shared()->cents);
        $this->assertSame(600, app(GrantFiguresInterface::class)->of($grant->id)->spent->cents);
    }

    public function test_the_list_says_which_file_is_of_which_expense_and_what_there_is_not(): void
    {
        $grant = $this->aGrant();
        $this->spent($grant, 5_000, 3_000, 'Dados', [
            new Voucher(null, 'https://example.com/privado', 'F-1', new DateTimeImmutable('2026-02-20'), 'B12345674', $this->aFile()),
            new Voucher(null, 'https://example.com/secreto', 'F-2'),
        ], 'Dados García', '2026-03-01');
        $this->spent($grant, 1_050, concept: '=HYPERLINK("https://example.com")', on: '2026-03-02');

        $bytes = app(XlsxWorkbook::class)->bytes([VouchersSheet::of($this->of($grant))], 'Justificantes');

        $this->assertSame(['Justificantes' => [
            ['Fichero', 'Fecha de pago', 'Partida', 'Concepto', 'Proveedor', 'Documento', 'Fecha de emisión', 'NIF', 'Importe', 'Imputado', 'Qué hay'],
            ['001 2026-03-01 Dados F-1.pdf', '2026-03-01', 'Premios en especie', 'Dados', 'Dados García', 'F-1', '2026-02-20', 'B12345674', 50, 30, 'Fichero'],
            ['', '2026-03-01', 'Premios en especie', 'Dados', 'Dados García', 'F-2', '', '', '', '', 'Solo un enlace'],
            ['', '2026-03-02', 'Premios en especie', "'=HYPERLINK(\"https://example.com\")", '', '', '', '', 10.5, 10.5, 'Sin justificante'],
            ['Total', '', '', '', '', '', '', '', '', 40.5, ''],
        ]], $this->workbook($bytes));
        $vouchers = $this->of($grant);
        $this->assertSame([1, 1, 16], [$vouchers->onlyLinks(), $vouchers->withoutVoucher(), $vouchers->bytes()]);
    }

    public function test_an_expense_whose_vouchers_went_is_not_one_without_any(): void
    {
        $grant = $this->aGrant();
        $entry = $this->spent($grant, 1_000);
        $this->spent($grant, 1_000);
        TreasuryEntryModel::query()->whereKey($entry->id)->update(['forgotten_at' => now(), 'forgotten_vouchers' => 1]);

        $vouchers = $this->of($grant);

        $this->assertSame([1, 1], [$vouchers->withoutVoucher(), $vouchers->lostTheirs()]);
        $this->assertEqualsCanonicalizing(['Borrado al acabar su plazo', 'Sin justificante'], array_map(static fn (array $row): mixed => $row[10], [...VouchersSheet::of($vouchers)->rows]));
    }

    /**
     * Whatever is written in the ZIP changes it, and what is not leaves it as it was
     */
    public function test_the_fingerprint_follows_what_is_in_it(): void
    {
        $grant = $this->aGrant();
        $entry = $this->spent($grant, 1_000, concept: 'Dados', vouchers: [$this->withFile('F-1')]);
        $before = $this->of($grant)->fingerprint();

        $this->spent($grant, 1_000, 0, 'De ninguna');
        $this->assertSame($before, $this->of($grant)->fingerprint());

        $seen = [$before];
        $this->editEntry($entry->id, $this->spending($grant, 1_000, 1_000, 'Otros dados'));
        $seen[] = $this->of($grant)->fingerprint();
        $this->editEntry($entry->id, $this->spending($grant, 1_000, 1_000, 'Otros dados', 'Ana García'));
        $seen[] = $this->of($grant)->fingerprint();
        $this->editEntry($entry->id, $this->spending($grant, 1_000, 900, 'Otros dados', 'Ana García'));
        $seen[] = $this->of($grant)->fingerprint();
        $this->replaceVouchers($entry->id, [$this->withFile('F-1')]);
        $seen[] = $this->of($grant)->fingerprint();
        $this->replaceVouchers($entry->id, [new Voucher(null, 'https://example.com')]);
        $seen[] = $this->of($grant)->fingerprint();
        $this->replaceVouchers($entry->id, []);
        $seen[] = $this->of($grant)->fingerprint();

        $this->assertCount(7, array_unique($seen));
    }

    private function of(Grant $grant): GrantVouchersDTO
    {
        return app(GrantVouchers::class)->of($grant->id);
    }
}
