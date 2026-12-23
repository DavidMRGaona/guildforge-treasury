<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Application\DTOs\GrantAccountDTO;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;

/**
 * What a grant is justified with, always worked out from the ledger: nothing of it is kept, not even
 * once it has been presented
 */
interface GrantAccountInterface
{
    /**
     * @throws GrantNotFoundException
     */
    public function of(string $grantId): GrantAccountDTO;
}
