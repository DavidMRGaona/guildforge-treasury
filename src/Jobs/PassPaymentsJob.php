<?php

declare(strict_types=1);

namespace Modules\Treasury\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Treasury\Application\DTOs\PassStepDTO;
use Modules\Treasury\Infrastructure\Services\PaymentPass;

/**
 * A pass over a source of payments, for a while: what is left goes on in another job, so no long
 * one is cut short by the worker
 */
final class PassPaymentsJob implements ShouldQueue
{
    use Queueable;

    /** Well under the minute a worker gives a job by default */
    private const float SECONDS = 20.0;

    /**
     * @param  int  $startedAt  the pass it is of: one started since takes its place
     * @param  float  $seconds  how long it goes on for before leaving the rest to another
     */
    public function __construct(
        public readonly string $sourceType,
        public readonly int $startedAt,
        public readonly PassStepDTO $step = new PassStepDTO,
        public readonly float $seconds = self::SECONDS,
    ) {}

    public function handle(PaymentPass $pass): void
    {
        $until = microtime(true) + $this->seconds;
        $step = $this->step;

        while ($step instanceof PassStepDTO) {
            $step = $pass->run($this->sourceType, $this->startedAt, $step);

            if ($step instanceof PassStepDTO && microtime(true) >= $until) {
                self::dispatch($this->sourceType, $this->startedAt, $step, $this->seconds);

                return;
            }
        }
    }
}
