<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a category files
 */
enum CategoryType: string
{
    case Income = 'income';

    case Expense = 'expense';

    /** Loans, deposits and money held for others: never part of the result of a year */
    case Equity = 'equity';
}
