<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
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

    public function test_an_entry_goes_with_one_of_two_lines(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $bank = $this->anAccount('Banco', iban: self::IBAN);
            $this->firstYear('2026-01-01', $this->opening([$bank->id => 0]));
            $entry = $this->anEntry(cents: 1_000, on: '2026-03-02', accountId: $bank->id, categoryId: $this->aCategory()->id);
            $this->importFile($bank->id, $this->norma43($this->norma43Account([['260302', -1_000, 'UNA'], ['260303', -1_000, 'OTRA']])));
            [$one, $two] = TreasuryStatementLineModel::query()->orderBy('position')->pluck('id')->all();
            $match = static function (string $line) use ($entry): void {
                app(StatementMatchServiceInterface::class)->match($line, [$entry->id], null);
            };

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $match($one);
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows(static fn () => $match($two), static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_entries'));
            DB::connection($first)->commit();

            $this->assertThrows(static fn () => $match($two), static fn (Throwable $e): bool => $e instanceof StatementRefusedException && $e->reason === StatementRefusal::EntryUnavailable);
            $this->assertDatabaseCount('treasury_statement_matches', 1);
        });
    }

    public function test_a_line_is_written_in_the_ledger_once(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $bank = $this->anAccount('Banco', iban: self::IBAN);
            $this->firstYear('2026-01-01', $this->opening([$bank->id => 0]));
            $this->importFile($bank->id, $this->norma43($this->norma43Account([['260302', -1_000, 'UNA']])));
            $line = TreasuryStatementLineModel::query()->sole()->id;
            $data = new StatementEntryDTO(EntryKind::Expense, 'Una', $this->aCategory()->id);
            $enter = static function () use ($line, $data): void {
                app(StatementMatchServiceInterface::class)->enter($line, $data, null);
            };

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $enter();
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($enter, static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_statement_lines'));
            DB::connection($first)->commit();

            $this->assertThrows($enter, static fn (Throwable $e): bool => $e instanceof StatementRefusedException && $e->reason === StatementRefusal::NotPending);
            $this->assertDatabaseCount('treasury_entries', 1);
        });
    }
}
