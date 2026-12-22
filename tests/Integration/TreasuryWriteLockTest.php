<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Integration;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\TreasuryWriteLock;
use Tests\Support\Modules\ModuleTestCase;
use Throwable;

/**
 * The lock itself: on PostgreSQL a second connection waits for it, which SQLite (one writer at a
 * time) needs no lock for
 */
final class TreasuryWriteLockTest extends ModuleTestCase
{
    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_it_needs_nothing_stored_beforehand(): void
    {
        DB::transaction(static function (): void {
            app(TreasuryWriteLock::class)->acquire();
            app(TreasuryWriteLock::class)->acquire();
        });

        $this->assertDatabaseCount('treasury_locks', 1);
    }

    public function test_outside_a_transaction_it_would_hold_nothing_so_it_is_refused(): void
    {
        // The test's own transaction, set aside
        $connection = DB::connection();
        $level = $connection->transactionLevel();
        $connection->rollBack(0);

        try {
            $this->assertThrows(static fn () => app(TreasuryWriteLock::class)->acquire(), LogicException::class);
            $this->assertThrows(static fn () => app(TreasuryWriteLock::class)->share(), LogicException::class);
        } finally {
            for ($i = 0; $i < $level; $i++) {
                $connection->beginTransaction();
            }
        }
    }

    public function test_somebody_else_waits_until_the_transaction_ends(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('SQLite writes one transaction at a time');
        }

        // Enabling the module took the lock in the test's own transaction, to create the usual
        // categories: let go first, or the other connection would wait for it for ever
        DB::connection()->rollBack(0);
        DB::connection()->beginTransaction();
        $name = DB::getDefaultConnection();
        config()->set('database.connections.treasury_other', config('database.connections.'.$name));
        $other = DB::connection('treasury_other');

        try {
            // The row committed, so what is waited for is its lock and not its creation
            $other->table('treasury_locks')->insertOrIgnore(['name' => 'treasury']);
            $other->statement("SET lock_timeout = '200ms'");
            $waits = function (string $lock) use ($other): void {
                $this->assertThrows(
                    static fn () => $other->table('treasury_locks')->where('name', 'treasury')->{$lock}()->value('name'),
                    static fn (Throwable $e): bool => $e instanceof QueryException && $e->getCode() === '55P03',
                );
            };

            // Entries share it and only keep out who wants it for itself
            app(TreasuryWriteLock::class)->share();
            $this->assertSame('treasury', $other->table('treasury_locks')->where('name', 'treasury')->sharedLock()->value('name'));
            $waits('lockForUpdate');

            app(TreasuryWriteLock::class)->acquire();
            $waits('lockForUpdate');
            $waits('sharedLock');
        } finally {
            DB::connection()->rollBack(0);
            DB::connection()->beginTransaction();
            $other->table('treasury_locks')->delete();
            DB::purge('treasury_other');
        }
    }
}
