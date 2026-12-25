<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

/**
 * What was done when a name was taken out
 */
final readonly class NameRemovalDTO
{
    /**
     * @param  int  $texts  how many say it no more
     * @param  int  $years  how many closed years say in their accounts that a name was taken out
     */
    public function __construct(
        public int $texts,
        public int $years,
    ) {}
}
