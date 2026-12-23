<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Entities\Budget;

final readonly class StartedDraftDTO
{
    /**
     * @param  list<string>  $leftOut  the names of the categories not copied, switched off since
     */
    public function __construct(
        public Budget $draft,
        public array $leftOut,
    ) {}
}
