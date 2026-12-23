<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\Services\EntryServiceInterface;
use Modules\Treasury\Application\Services\FiscalYearServiceInterface;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryKind;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Tests\Support\CreatesTreasury;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * Two people undo the same entry at once, on two connections of PostgreSQL. Entries share the lock
 * of the treasury, so only that of the row makes the second one wait.
 */
final class SimultaneousReversalsTest extends ModuleTestCase
{
    use CreatesTreasury;

    /** Every table of the module, those that point to others first */
    private const array TABLES = [
        'treasury_vouchers', 'treasury_entries', 'treasury_activities', 'treasury_balance_checks', 'treasury_opening_balances', 'treasury_opening_equity', 'treasury_pendings',
        'treasury_changes', 'treasury_fiscal_years', 'treasury_accounts', 'treasury_categories', 'treasury_locks',
    ];

    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_the_second_one_waits_for_the_first_and_is_told(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('SQLite writes one transaction at a time');
        }

        $this->travelTo('2026-06-15 10:00:00');
        $first = DB::getDefaultConnection();
        config()->set('database.connections.treasury_other', config('database.connections.'.$first));
        // Out of the test's own transaction: the other connection only sees what is committed
        DB::connection()->rollBack(0);

        try {
            $entry = $this->anApprovedEntry();
            $left = Money::fromCents(5_000);

            DB::beginTransaction();
            $this->undo($entry, $left);

            DB::setDefaultConnection('treasury_other');
            DB::statement("SET lock_timeout = '200ms'");
            $this->assertThrows(
                fn () => $this->undo($entry, $left),
                static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03' && str_contains($e->getSql(), 'treasury_entries'),
            );

            DB::connection($first)->commit();
            $this->assertThrows(
                fn () => $this->undo($entry, $left),
                static fn (Throwable $e): bool => $e instanceof EntryRefusedException && $e->reason === EntryRefusal::ChangedMeanwhile,
            );
            $this->assertDatabaseCount('treasury_entries', 2);
        } finally {
            DB::setDefaultConnection($first);
            DB::purge('treasury_other');
            DB::connection()->rollBack(0);

            foreach (self::TABLES as $table) {
                DB::table($table)->delete();
            }

            DB::beginTransaction();
        }
    }

    private function anApprovedEntry(): Entry
    {
        $year = $this->firstYear('2025-01-01');
        app(FiscalYearServiceInterface::class)->openNext(null);
        $entry = $this->anEntry(EntryKind::Expense, 5_000, '2025-02-01', categoryId: $this->aCategory()->id);
        $this->approved($year);

        return $entry;
    }

    private function undo(Entry $entry, Money $left): Entry
    {
        return app(EntryServiceInterface::class)->reverse(
            $entry->id,
            new ReversalDataDTO(new DateTimeImmutable('2026-02-01'), Money::fromCents(1_000), 'Contraasiento', 'De más'),
            $left,
            null,
        );
    }
}
