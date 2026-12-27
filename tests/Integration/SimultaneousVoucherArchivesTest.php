<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Treasury\Application\DTOs\GrantAccountDTO;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Modules\Treasury\Infrastructure\Archives\VoucherArchivePreparation;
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

            // The preparation reads the ledger twice: to write the ZIP, and again when it hands it over.
            // Right after the second somebody takes the name out
            $this->afterReading(2, function () use ($other, $grant, $entry): void {
                $first = DB::getDefaultConnection();
                DB::setDefaultConnection($other);

                try {
                    DB::statement("SET lock_timeout = '200ms'");
                    $this->editEntry($entry->id, $this->spending($grant, 1_000, 1_000, 'Dados'));
                    $this->assertThrows(
                        static fn (): int => app(VoucherArchivesInterface::class)->withdrawOutdated(),
                        static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_voucher_archives'),
                    );
                } finally {
                    DB::setDefaultConnection($first);
                }
            });
            app(VoucherArchivePreparation::class)->prepare(TreasuryVoucherArchiveModel::query()->sole()->id, null);
            $this->assertCount(1, $this->archiveFiles());

            $this->assertSame(1, app(VoucherArchivesInterface::class)->withdrawOutdated());
            $this->assertSame([], $this->archiveFiles());
        });
    }

    /**
     * Does something once the account of a grant has been read so many times, and before whoever read it
     * goes on with what it said
     *
     * @param  Closure(): void  $do
     */
    private function afterReading(int $times, Closure $do): void
    {
        $accounts = app(GrantAccountInterface::class);
        $double = $this->createStub(GrantAccountInterface::class);
        $double->method('of')->willReturnCallback(static function (string $grantId) use ($accounts, $do, &$times): GrantAccountDTO {
            $account = $accounts->of($grantId);

            if (--$times === 0) {
                $do();
            }

            return $account;
        });
        $this->app->instance(GrantAccountInterface::class, $double);
    }
}
