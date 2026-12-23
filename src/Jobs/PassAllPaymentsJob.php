<?php

declare(strict_types=1);

namespace Modules\Treasury\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Treasury\Application\Services\PaymentSourcesInterface;

/**
 * Every night: a notice may never arrive
 */
final class PassAllPaymentsJob implements ShouldQueue
{
    use Queueable;

    public function handle(PaymentSourcesInterface $sources): void
    {
        $sources->passAll();
    }
}
