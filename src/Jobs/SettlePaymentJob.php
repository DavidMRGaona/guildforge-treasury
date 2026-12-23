<?php

declare(strict_types=1);

namespace Modules\Treasury\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Treasury\Application\Services\PaymentFollowerInterface;

/**
 * Something was announced of a payment. What it was is written down already: if this never runs or
 * its source cannot be read, the next pass deals with it.
 */
final class SettlePaymentJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $sourceType,
        public readonly string $sourceId,
    ) {}

    public function handle(PaymentFollowerInterface $follower): void
    {
        $follower->settle($this->sourceType, $this->sourceId);
    }
}
