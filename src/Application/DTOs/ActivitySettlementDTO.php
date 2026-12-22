<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

final readonly class ActivitySettlementDTO
{
    /**
     * @param  SettlementDTO  $total  with everything there has been, in every fiscal year
     * @param  list<ActivityYearDTO>  $years  those with anything of it, in order
     */
    public function __construct(
        public SettlementDTO $total,
        public array $years,
    ) {}
}
