<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Modules\Entities\Module;
use App\Domain\Payments\PaymentNotice;
use App\Infrastructure\Modules\Services\ModuleMigrationRunner;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Application\Services\VoucherServiceInterface;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;

/**
 * Uninstalling the module with its data undoes every migration, whatever there is stored: one that
 * the data refuses leaves the module disabled and its data out of reach
 */
final class UninstallTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
    use StoresVoucherFiles;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 10:00:00');
    }

    public function test_it_goes_whole_with_vouchers_of_every_kind(): void
    {
        $bank = $this->anAccount();
        $this->firstYear('2026-01-01', $this->opening([$bank->id => 100_000]));
        app(VoucherServiceInterface::class)->save($this->anEntry()->id, new VoucherList([
            new Voucher(null, null, file: $this->aFile()),
            new Voucher(null, 'https://example.org/recibo'),
            new Voucher(null, 'https://example.org/factura', file: $this->aFile()),
        ]), new VoucherList()->fingerprint(), null);

        $this->uninstalled();
    }

    public function test_it_goes_whole_while_vouchers_wait_with_their_payment(): void
    {
        InMemoryPaymentSource::install($this->app);
        $accounts = $this->accountsForPayments();
        $year = $this->firstYear('2026-01-01', $this->opening(array_fill_keys($accounts, 0)));
        $this->followPayments();
        $this->paid();
        $this->announce(PaymentNotice::Recorded);
        app(VoucherServiceInterface::class)->save($this->theEntry()->id, new VoucherList([new Voucher(null, null, file: $this->aFile())]), new VoucherList()->fingerprint(), null);
        app(FiscalYearServiceInterface::class)->delete($year->id, null);
        $this->assertDatabaseHas('treasury_vouchers', ['entry_id' => null]);

        $this->uninstalled();
    }

    private function uninstalled(): void
    {
        $module = $this->findModule('treasury');
        $this->assertInstanceOf(Module::class, $module);

        if (DB::connection()->getDriverName() === 'sqlite') {
            // Its tables are built again to change them, which their foreign keys only allow outside a
            // transaction, as when really uninstalling. The next test of the process migrates again
            DB::commit();
            RefreshDatabaseState::$migrated = false;
        }

        app(ModuleMigrationRunner::class)->rollbackAll($module);

        $this->assertSame([], array_values(array_filter(Schema::getTableListing(schemaQualified: false), static fn (string $table): bool => str_starts_with($table, 'treasury_'))));
        $this->assertSame(0, DB::table('migrations')->where('migration', 'like', '%treasury%')->count());
    }
}
