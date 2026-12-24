<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Application\DTOs\ActivitySettlementDTO;
use Modules\Treasury\Application\DTOs\SettlementDTO;

/**
 * What was expected against what the ledger says («liquidación del presupuesto»), as it is now. A
 * reversal takes from the fiscal year it is entered in, so an approved one never moves. Transfers,
 * loans, deposits and money held for others are neither income nor expense.
 */
interface SettlementServiceInterface
{
    /**
     * What counts in its result so far: what settles something pending counted in another year. What
     * the year itself leaves pending is told in its accounts. Once closed, all it was closed with.
     */
    public function ofYear(string $fiscalYearId): SettlementDTO;

    /**
     * All that has been collected and paid for it, whatever year it counts in
     */
    public function ofActivity(string $activityId): ActivitySettlementDTO;
}
