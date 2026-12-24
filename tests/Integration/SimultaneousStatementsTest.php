<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * Two people deal with the same statement at once, on two connections of PostgreSQL
 */
final class SimultaneousStatementsTest extends ModuleTestCase
{
    use CreatesTreasury;
    use ImportsStatements;
    use WritesOnTwoConnections;

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    protected function tearDown(): void
    {
        $this->forgetStatementFiles();

        parent::tearDown();
    }

    public function test_the_same_file_is_imported_once(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $bank = $this->anAccount('Banco', iban: self::IBAN);
            $this->firstYear('2026-01-01', $this->opening([$bank->id => 0]));
            $import = fn () => $this->importFile($bank->id, $this->norma43($this->norma43Account([['260302', 3_000]])));

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $import();
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($import, static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_locks'));
            DB::connection($first)->commit();

            $this->assertThrows($import, static fn (Throwable $e): bool => $e instanceof StatementRefusedException && $e->reason === StatementRefusal::NothingNew);
            $this->assertDatabaseCount('treasury_statement_lines', 1);
        });
    }
}
