<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What an entry of the ledger is
 */
enum EntryKind: string
{
    case Income = 'income';

    case Expense = 'expense';

    /** Money moved between two accounts of the association: never part of the result of a year */
    case Transfer = 'transfer';

    /** A movement of a loan, a deposit or money held for others: no part of the result either */
    case Equity = 'equity';

    /**
     * The categories it is filed in; none for a transfer
     */
    public function categoryType(): ?CategoryType
    {
        return match ($this) {
            self::Income => CategoryType::Income,
            self::Expense => CategoryType::Expense,
            self::Equity => CategoryType::Equity,
            self::Transfer => null,
        };
    }

    /**
     * Whether it may be of an activity: only what counts in a result is
     */
    public function takesActivity(): bool
    {
        return $this === self::Income || $this === self::Expense;
    }
}
