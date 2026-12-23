<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use App\Application\Payments\DTOs\PaymentDescriptionDTO;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who paid what comes from other modules, asked to its source each time, for whoever looks: who may
 * not see it reads a neutral title. Never kept, in the ledger nor in its history or the log.
 */
interface PayersInterface
{
    /**
     * All of them at once: a source is asked once per call
     *
     * @param  array<string, array{type: string, id: string}>  $payments  the source and the id there, by whatever tells them apart
     * @return array<string, PaymentDescriptionDTO> those its source describes now, by the same
     */
    public function of(array $payments, ?Authenticatable $viewer): array;
}
