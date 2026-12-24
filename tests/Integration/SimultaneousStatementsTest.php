<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use App\Domain\Payments\PaymentNotice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\StatementEntryDTO;
use Modules\Treasury\Application\Services\StatementMatchServiceInterface;
use Modules\Treasury\Application\Services\TreasurySettingsInterface;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\PendingDirection;
use Modules\Treasury\Domain\Enums\StatementRefusal;
use Modules\Treasury\Domain\Exceptions\StatementRefusedException;
use Modules\Treasury\Domain\ValueObjects\StartMonth;
use Modules\Treasury\Domain\ValueObjects\TreasurySettings;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Modules\Treasury\Tests\Support\FollowsPayments;
use Modules\Treasury\Tests\Support\ImportsStatements;
use Modules\Treasury\Tests\Support\WritesOnTwoConnections;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Payments\InMemoryPaymentSource;
use Throwable;

/**
 * Two people deal with the same statement at once, on two connections of PostgreSQL
 */
final class SimultaneousStatementsTest extends ModuleTestCase
{
    use CreatesTreasury;
    use FollowsPayments;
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

    public function test_undoing_a_line_and_deleting_its_entry_wait_for_each_other_in_order(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $bank = $this->anAccount('Banco', iban: self::IBAN);
            $this->firstYear('2026-01-01', $this->opening([$bank->id => 0]));
            $this->importFile($bank->id, $this->norma43($this->norma43Account([['260302', -1_000, 'UNA']])));
            $line = TreasuryStatementLineModel::query()->sole()->id;
            $matching = app(StatementMatchServiceInterface::class);
            $entry = $matching->enter($line, new StatementEntryDTO(EntryKind::Expense, 'Una', $this->aCategory()->id), null);
            $read = $matching->undoing($line)->fingerprint;

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $this->deleteEntry($entry->id);
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            // It waits for the entry, having taken nothing the other one needs
            $this->assertThrows(static fn () => app(StatementMatchServiceInterface::class)->undo($line, $read, null), static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_starts_with($e->getSql(), 'select * from "treasury_entries"'));
            DB::connection($first)->commit();

            $this->assertThrows(static fn () => app(StatementMatchServiceInterface::class)->undo($line, $read, null), static fn (Throwable $e): bool => $e instanceof StatementRefusedException && $e->reason === StatementRefusal::LineChanged);
        });
    }

    public function test_the_night_and_somebody_match_the_same_line_once(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            InMemoryPaymentSource::install($this->app);
            [$bank, $unclassified] = [$this->anAccount()->id, $this->anAccount('Por clasificar')->id];
            // The row of the module, which the core writes them through, is undone with the test's own transaction
            $settings = new TreasurySettings(StartMonth::of(1), ['transfer' => $bank], $unclassified);
            $this->mock(TreasurySettingsInterface::class)->shouldReceive('current')->andReturn($settings);
            $this->firstYear('2026-01-01', $this->opening([$bank => 0, $unclassified => 0]));
            $this->importFile($bank, $this->norma43($this->norma43Account([['260312', 3_000, 'DE ANA']])), fileAccount: 0);
            $this->followPayments();
            $this->paid();
            $this->announce(PaymentNotice::Recorded);
            $line = TreasuryStatementLineModel::query()->sole()->id;

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            app(StatementMatchServiceInterface::class)->match($line, [$this->theEntry()->id], null);
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows(static fn () => app(StatementMatchServiceInterface::class)->matchFees(), static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_statement_lines'));
            DB::connection($first)->commit();

            $this->assertSame(0, app(StatementMatchServiceInterface::class)->matchFees());
            $this->assertDatabaseCount('treasury_statement_matches', 1);
        });
    }

    /**
     * The line, then the entry, then what it settles: whoever writes an entry of the same pending
     * waits for it having taken nothing the other needs
     */
    public function test_a_line_and_an_entry_that_settle_the_same_wait_for_each_other(): void
    {
        $this->onTwoConnections(function (string $other): void {
            $this->travelTo('2026-06-15 10:00:00');
            $bank = $this->anAccount('Banco', iban: self::IBAN);
            $this->firstYear('2026-01-01', $this->opening([$bank->id => 0], [], [$this->pending(PendingDirection::Payable, 'Luz', 1_500)]));
            $pending = TreasuryPendingModel::query()->sole()->id;
            $category = $this->aCategory()->id;
            $this->importFile($bank->id, $this->norma43($this->norma43Account([['260302', -1_000, 'LUZ']])));
            $line = TreasuryStatementLineModel::query()->sole()->id;
            $enter = static fn () => app(StatementMatchServiceInterface::class)->enter($line, new StatementEntryDTO(EntryKind::Expense, 'Luz', $category, settlesPendingId: $pending), null);

            $first = DB::getDefaultConnection();
            DB::beginTransaction();
            $this->anEntry(cents: 1_000, on: '2026-03-02', categoryId: $category, settles: $pending);
            DB::setDefaultConnection($other);
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows($enter, static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_pendings'));
            DB::connection($first)->commit();

            // 5 € were left, and it settles no more than those
            $this->assertSame(500, $enter()->settles?->amount->cents);
            $this->assertSame(0, $this->leftOf($pending));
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
