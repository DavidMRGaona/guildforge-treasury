<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\Enums\VoucherArchiveStatus;

/**
 * How the ZIP of the vouchers of a grant is now
 */
final readonly class VoucherArchiveStandingDTO
{
    /**
     * @param  VoucherArchiveStatus|null  $status  null when there is none, or the one there was is of no use any more
     * @param  DateTimeImmutable|null  $expiresAt  once it is ready
     * @param  list<string>  $unreadable  ids of the vouchers whose file could not be read
     */
    public function __construct(
        public ?VoucherArchiveStatus $status = null,
        public ?DateTimeImmutable $expiresAt = null,
        public array $unreadable = [],
        public bool $isStoreDown = false,
    ) {}
}
