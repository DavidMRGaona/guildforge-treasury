<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Enums;

/**
 * What a payment waits for before the ledger says it. It is tried again on every pass.
 */
enum WaitReason: string
{
    /** «Pendiente de ejercicio»: the year of its day is not open yet, or none is */
    case FiscalYear = 'fiscal_year';

    /** Its year is approved and no other takes entries */
    case OpenYear = 'open_year';

    /** Its day has not come */
    case Day = 'day';

    /** Neither its method nor «Pendiente de clasificar» has an account */
    case Account = 'account';

    /** It is past what an entry may be */
    case Cap = 'cap';
}
