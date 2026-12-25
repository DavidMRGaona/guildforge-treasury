<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Application\DTOs\PaymentPreviewDTO;
use Modules\Treasury\Application\DTOs\PaymentSourceDTO;
use Modules\Treasury\Domain\Enums\PaymentRefusal;
use Modules\Treasury\Domain\Exceptions\PaymentRefusedException;

/**
 * Which payments of other modules the ledger follows. None until somebody asks for it, since their
 * entries are not deleted by hand; from then on, always.
 */
interface PaymentSourcesInterface
{
    /**
     * Those offered now, and those followed whose module is off
     *
     * @return list<PaymentSourceDTO>
     */
    public function all(): array;

    public function refusal(string $type): ?PaymentRefusal;

    /**
     * @throws PaymentRefusedException when it is refused, or it cannot be read now
     */
    public function preview(string $type): PaymentPreviewDTO;

    /**
     * Follows it from the first day of the first fiscal year: what there is comes in with the pass
     * that starts then
     *
     * @param  string  $read  PaymentPreviewDTO::$read of what somebody saw: refused when they would go elsewhere now.
     *                        A payment that has arrived since then changes nothing.
     *
     * @throws PaymentRefusedException
     */
    public function activate(string $type, string $read, ?string $actorId): void;

    /**
     * Starts a pass over every one followed once the surrounding transaction ends, if any: every
     * payment is compared with the ledger again, and what waits is tried again. Any number of them
     * leave the same.
     */
    public function passAll(): void;
}
