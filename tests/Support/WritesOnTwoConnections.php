<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Two people write at once, on two connections of PostgreSQL and with the services as they are. What
 * is written is really committed, so everything the module keeps is deleted afterwards.
 */
trait WritesOnTwoConnections
{
    /**
     * @param  Closure(string): void  $test  given the name of the other connection
     */
    protected function onTwoConnections(Closure $test): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('SQLite writes one transaction at a time');
        }

        $first = DB::getDefaultConnection();
        config()->set('database.connections.treasury_other', config('database.connections.'.$first));
        // Out of the test's own transaction: the other connection only sees what is committed
        DB::connection()->rollBack(0);

        try {
            $test('treasury_other');
        } finally {
            DB::setDefaultConnection($first);
            DB::purge('treasury_other');
            DB::connection()->rollBack(0);

            // Every table of the module, those that point to others first
            foreach ([
                'treasury_statement_matches', 'treasury_statement_lines', 'treasury_statement_imports', 'treasury_statement_layouts', 'treasury_annual_accounts', 'treasury_vouchers', 'treasury_grant_shares', 'treasury_write_offs', 'treasury_entries', 'treasury_pendings', 'treasury_grant_reminders', 'treasury_voucher_archives', 'treasury_grants', 'treasury_payments', 'treasury_payment_notices', 'treasury_payment_sources', 'treasury_budget_lines', 'treasury_budgets', 'treasury_activities', 'treasury_balance_checks', 'treasury_opening_balances',
                'treasury_opening_equity', 'treasury_changes', 'treasury_fiscal_years', 'treasury_accounts', 'treasury_categories', 'treasury_locks',
            ] as $table) {
                DB::table($table)->delete();
            }

            DB::beginTransaction();
        }
    }
}
