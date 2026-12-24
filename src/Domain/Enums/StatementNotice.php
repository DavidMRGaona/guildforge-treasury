<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What is said of a bank statement without refusing it
 */
enum StatementNotice: string
{
    /** Norma 43: the end of the file is missing, or counts another number of records */
    case RecordCount = 'record_count';

    /** Its balances do not follow from its movements: its final balance is not to be trusted */
    case Balances = 'balances';

    /** A sheet: there are movements above the row chosen as its header, which are not read */
    case Above = 'above';
}
