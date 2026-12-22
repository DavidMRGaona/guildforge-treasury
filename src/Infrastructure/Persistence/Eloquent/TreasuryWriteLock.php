<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Persistence\Eloquent;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What keeps the rules of the treasury true while two people write at once: one row of
 * `treasury_locks`, which exists whatever the treasury holds. Whatever changes the fiscal years,
 * the opening, the accounts, the categories or the settings takes it first, before any other row,
 * and only then reads what its rules look at: whoever comes second waits and decides on what the
 * first one left. These changes are rare, so waiting for each other costs nothing. The entries of
 * the ledger, which are many, share it.
 *
 * Only PostgreSQL takes the lock; SQLite writes one transaction at a time anyway. Not final: the
 * tests stand in for it to write while somebody waits.
 */
class TreasuryWriteLock
{
    private const string TABLE = 'treasury_locks';

    private const string NAME = 'treasury';

    /**
     * For itself until the surrounding transaction ends
     *
     * @throws LogicException outside a transaction, where it would hold nothing
     */
    public function acquire(): void
    {
        $this->row()->lockForUpdate()->value('name');
    }

    /**
     * Shared until the surrounding transaction ends: entries never wait for each other, and no year,
     * account, category nor opening changes meanwhile
     *
     * @throws LogicException outside a transaction, where it would hold nothing
     */
    public function share(): void
    {
        $this->row()->sharedLock()->value('name');
    }

    private function row(): Builder
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The treasury is locked inside a transaction');
        }

        // The row, created by whoever needs it first. In a savepoint, so nothing about creating it
        // can abort the surrounding transaction (PostgreSQL)
        DB::transaction(static fn (): int => DB::table(self::TABLE)->insertOrIgnore(['name' => self::NAME]));

        return DB::table(self::TABLE)->where('name', self::NAME);
    }
}
