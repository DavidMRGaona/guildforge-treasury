<?php

declare(strict_types=1);

namespace Modules\Treasury\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Treasury\Application\Services\RecordRetentionInterface;

/**
 * Every night: the suppliers, payers and vouchers of the years nobody may ask about any more
 */
final class ForgetOldRecordsJob implements ShouldQueue
{
    use Queueable;

    public function handle(RecordRetentionInterface $records): void
    {
        $records->forgetOld();
    }
}
