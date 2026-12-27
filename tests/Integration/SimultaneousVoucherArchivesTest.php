<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Infrastructure\Archives\GrantVouchers;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryVoucherArchiveModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\KeepsVoucherArchives;
use Modules\Treasury\Tests\Support\SpendsGrants;
use Modules\Treasury\Tests\Support\StoresVoucherFiles;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * The ledger changes while a ZIP with what it said is being handed over, on two connections of
 * PostgreSQL
 */
final class SimultaneousVoucherArchivesTest extends ModuleTestCase
{
    use CreatesTreasury;
    use KeepsVoucherArchives;
    use SpendsGrants;
    use StoresVoucherFiles;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_one_being_handed_over_is_waited_for_and_goes(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            Queue::fake();
            $this->firstYear();
            // The usual ones were undone with the transaction of the test
            $this->aCategory('Premios en especie');
            $grant = $this->aGrant();
            $entry = $this->spent($grant, 1_000, concept: 'Dados de Ana García', vouchers: [$this->withFile('F-1')]);
            app(VoucherArchivesInterface::class)->request($grant->id, null);
            $name = str_repeat('a', 40).'.zip';
            mkdir($this->archiveFolder(), 0700);
            file_put_contents($this->archiveFolder().'/'.$name, 'PK');

            // Handed over with what the ledger said, and not committed yet
            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            TreasuryVoucherArchiveModel::query()->lockForUpdate()->sole()->update([
                'status' => 'ready', 'file' => $name, 'fingerprint' => app(GrantVouchers::class)->of($grant->id)->fingerprint(), 'expires_at' => now()->addDay(),
            ]);

            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->editEntry($entry->id, $this->spending($grant, 1_000, 1_000, 'Dados'));
            $this->assertThrows(
                static fn (): int => app(VoucherArchivesInterface::class)->withdrawOutdated(),
                static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_voucher_archives'),
            );
            DB::connection($first)->commit();

            $this->assertSame(1, app(VoucherArchivesInterface::class)->withdrawOutdated());
            $this->assertSame([], $this->archiveFiles());
        });
    }
}
