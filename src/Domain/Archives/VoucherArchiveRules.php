<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Archives;

/**
 * Limits of the ZIP with the vouchers of a grant
 */
final class VoucherArchiveRules
{
    /** How long it can be downloaded. The privacy policy says it: change both together */
    public const int LIFETIME_DAYS = 3;

    /** What its files may take: the queue does nothing else while they are read */
    public const int MAX_BYTES = 200 * 1024 * 1024;

    /** So many files in a row that cannot be read are the store's fault, not theirs */
    public const int STORE_IS_DOWN_AFTER = 3;

    /** One nobody has finished by then was lost with its job. Longer than every attempt together */
    public const int ABANDONED_AFTER_HOURS = 2;

    /** Files no ZIP is known by go after this time, longer than an attempt takes */
    public const int ORPHAN_AFTER_MINUTES = 60;
}
