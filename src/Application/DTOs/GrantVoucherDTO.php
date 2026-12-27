<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;

/**
 * A line of the list of vouchers of a grant: one for each voucher, and one for an expense without any
 */
final readonly class GrantVoucherDTO
{
    /**
     * @param  bool  $isFirst  of its expense, whose amounts are told only once
     * @param  string|null  $name  of its file inside the ZIP; null without a file
     */
    public function __construct(
        public GrantExpenseDTO $expense,
        public ?Voucher $voucher,
        public bool $isFirst,
        public ?string $name,
    ) {}

    public function file(): ?VoucherFile
    {
        return $this->voucher?->file;
    }

    public function isOnlyLink(): bool
    {
        return $this->voucher instanceof Voucher && ! $this->voucher->file instanceof VoucherFile;
    }
}
