<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a category files. Those of income and expense come with the ledger.
 */
enum CategoryType: string
{
    /** Loans, deposits and money held for others: never part of the result of a year */
    case Equity = 'equity';
}
