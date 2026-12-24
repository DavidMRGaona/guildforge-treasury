<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What the file of a bank statement is
 */
enum StatementFormat: string
{
    /** Notebook 43 of the Spanish banks: fixed records with the balances and totals of the account */
    case Norma43 = 'norma43';

    case Xlsx = 'xlsx';

    case Csv = 'csv';
}
