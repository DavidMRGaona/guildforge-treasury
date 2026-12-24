<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;

/**
 * A voucher as somebody writes it, before its new file is stored
 */
final readonly class VoucherDraftDTO
{
    /**
     * @param  string|null  $id  of the one it changes; null for a new one
     * @param  VoucherFile|null  $file  the one it has already and keeps, as stored and never as a form says
     * @param  string|null  $upload  the local path of a new one, which takes the place of the one it had
     */
    public function __construct(
        public ?string $id,
        public ?string $url,
        public ?string $documentNumber = null,
        public ?DateTimeImmutable $issuedOn = null,
        public ?string $issuerTaxId = null,
        public ?VoucherFile $file = null,
        #[\SensitiveParameter]
        public ?string $upload = null,
    ) {}
}
