<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use DateTimeImmutable;

/**
 * Who paid or was paid, the notes and the vouchers of the entries, which are not kept for ever: they go
 * once the site's period for the accounts is over (`RetentionPeriodKey::AccountingRecords`), counted from
 * the moment the accounts of their year were approved here. The figures, the dates, the concepts and the
 * accounts never do.
 */
interface RecordRetentionInterface
{
    /**
     * Those of every year whose period is over, wherever they were copied. What a grant pays for, with the
     * other expenses of its activity, waits until it is closed and the same time has passed since it had to
     * be justified; what is of a loan, a deposit or money of others, until nothing is left of it. Nothing
     * goes while the period is off or cannot be read.
     *
     * @return int entries it was done to
     */
    public function forgetOld(): int;

    /**
     * Until when a year keeps them; null while its accounts are not approved, and without a period
     */
    public function endsOn(string $fiscalYearId): ?DateTimeImmutable;
}
