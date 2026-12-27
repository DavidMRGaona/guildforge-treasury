<?php

declare(strict_types=1);

namespace Modules\Treasury\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Treasury\Application\Services\VoucherArchivesInterface;

/**
 * Every hour: the ZIPs of vouchers whose time is up
 */
final class PruneVoucherArchivesJob implements ShouldQueue
{
    use Queueable;

    public function handle(VoucherArchivesInterface $archives): void
    {
        $archives->prune();
    }
}
