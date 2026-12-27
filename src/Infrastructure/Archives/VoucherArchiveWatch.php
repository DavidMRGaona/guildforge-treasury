<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Archives;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;
use Throwable;

/**
 * Deletes the ZIPs that are not what the ledger says any more as soon as a change is committed: what
 * was taken out of the ledger, a name or a document, does not live on in a copy. Bound once for each
 * request or job.
 */
final class VoucherArchiveWatch
{
    /** Something has changed since they were last looked at */
    private bool $isDue = false;

    public function __construct(private readonly VoucherArchivesInterface $archives) {}

    /**
     * However many times it is called in a transaction, they are looked at once
     */
    public function changed(): void
    {
        $this->isDue = true;

        DB::afterCommit(function (): void {
            if (! $this->isDue) {
                return;
            }
            $this->isDue = false;

            try {
                $this->archives->withdrawOutdated();
            } catch (Throwable $failure) {
                // The change is made. One that stays is refused when it is asked for, and goes within the hour
                Log::error('The ZIPs of vouchers could not be looked at after a change', ['exception' => $failure::class]);
            }
        });
    }
}
