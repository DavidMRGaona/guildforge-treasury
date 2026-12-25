<?php

declare(strict_types=1);

namespace Modules\Treasury\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Treasury\Application\Services\HistoryRetentionInterface;

/**
 * Every night: the changes nobody has to answer for any more
 */
final class ForgetOldHistoryJob implements ShouldQueue
{
    use Queueable;

    public function handle(HistoryRetentionInterface $history): void
    {
        $history->forgetOld();
    }
}
