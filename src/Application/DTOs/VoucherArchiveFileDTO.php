<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

/**
 * A ZIP open to be handed over
 */
final readonly class VoucherArchiveFileDTO
{
    /**
     * @param  resource  $stream
     * @param  string  $grant  how the grant is called
     */
    public function __construct(
        public mixed $stream,
        public int $bytes,
        public string $grant,
    ) {}
}
