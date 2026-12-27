<?php

declare(strict_types=1);

namespace Modules\Treasury\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Treasury\Infrastructure\Archives\VoucherArchivePreparation;
use Throwable;

/**
 * Prepares the ZIP with the vouchers of a grant. It carries ids only.
 */
final class BuildVoucherArchiveJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Under the `retry_after` of the queue, so no other worker takes it while this one is still at it */
    public int $timeout = 540;

    /** One that takes too long would again */
    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $archiveId,
        public readonly ?string $actorId,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(VoucherArchivePreparation $preparation): void
    {
        $preparation->prepare($this->archiveId, $this->actorId);
    }

    public function failed(?Throwable $failure): void
    {
        app(VoucherArchivePreparation::class)->fail($this->archiveId, $this->actorId, $failure);
    }
}
