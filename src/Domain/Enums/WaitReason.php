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

    /** An approved year says it already, and no other takes what changed of it */
    case Change = 'change';

    /** An approved year says it, and no other takes what undoes it */
    case Annulment = 'annulment';

    /** Its day has not come */
    case Day = 'day';

    /** Neither its method nor «Pendiente de clasificar» has an account */
    case Account = 'account';

    /** It is past what an entry may be */
    case Cap = 'cap';

    /**
     * Those of a payment the ledger says already: what waits is what changed of it
     *
     * @return list<self>
     */
    public static function ofAChange(): array
    {
        return [self::Change, self::Annulment];
    }
}
