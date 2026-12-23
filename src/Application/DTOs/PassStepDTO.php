<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\PassPhase;

/**
 * Where a pass over a source of payments is
 */
final readonly class PassStepDTO
{
    /**
     * @param  string|null  $cursor  the last payment looked at, or the source's own while its history is read
     * @param  int  $pages  pages of the history read
     * @param  bool  $hasFailed  something could not be looked at
     * @param  list<string>  $rejectedIds  what its history has left out so far
     */
    public function __construct(
        public PassPhase $phase = PassPhase::Pending,
        public ?string $cursor = null,
        public int $pages = 0,
        public bool $hasFailed = false,
        public array $rejectedIds = [],
        public int $rejectedCount = 0,
    ) {}
}
