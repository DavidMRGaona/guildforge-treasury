<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * Why a bank statement is not read. Nothing of it is imported then.
 */
enum StatementProblem: string
{
    /** Norma 43: a record that is none of the known ones, is out of its place or holds what it cannot */
    case Record = 'record';

    /** Norma 43: it ends before its accounts do */
    case Cut = 'cut';

    /** Norma 43: its movements do not add up to what the bank says of them */
    case Totals = 'totals';

    /** Norma 43: the account is not in euros */
    case Currency = 'currency';

    /** It has no movement */
    case Empty = 'empty';

    /** A sheet: some of the columns chosen are not in it */
    case Columns = 'columns';

    /** A sheet: a cell is not a day */
    case Day = 'day';

    /** A sheet: a cell is not an amount, or a movement has none or two */
    case Amount = 'amount';

    case TooMany = 'too_many';
}
