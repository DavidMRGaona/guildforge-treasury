<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;

/**
 * The vouchers a grant is justified with, as the ledger says now: those of the expenses that are still
 * of it, in the order of its account
 */
final readonly class GrantVouchersDTO
{
    /**
     * @param  string  $grant  how it is called
     * @param  list<GrantVoucherDTO>  $lines
     */
    public function __construct(
        public string $grantId,
        public string $grant,
        public array $lines,
    ) {}

    /**
     * @return list<GrantVoucherDTO>
     */
    public function withFile(): array
    {
        return array_values(array_filter($this->lines, static fn (GrantVoucherDTO $line): bool => $line->file() instanceof VoucherFile));
    }

    public function bytes(): int
    {
        return array_sum(array_map(static fn (GrantVoucherDTO $line): int => $line->file()->bytes ?? 0, $this->lines));
    }

    /**
     * How many vouchers are only a link to another place
     */
    public function onlyLinks(): int
    {
        return count(array_filter($this->lines, static fn (GrantVoucherDTO $line): bool => $line->isOnlyLink()));
    }

    /**
     * How many expenses never had a voucher
     */
    public function withoutVoucher(): int
    {
        return count(array_filter($this->lines, static fn (GrantVoucherDTO $line): bool => ! $line->voucher instanceof Voucher && ! $line->expense->lostItsVouchers()));
    }

    /**
     * How many expenses had some, which went at the end of their period
     */
    public function lostTheirs(): int
    {
        return count(array_filter($this->lines, static fn (GrantVoucherDTO $line): bool => $line->expense->lostItsVouchers()));
    }

    /**
     * What the expenses told add up to of the grant. What was spent before the first fiscal year is in none
     */
    public function shared(): Money
    {
        return Money::sum(array_map(static fn (GrantVoucherDTO $line): Money => $line->isFirst ? $line->expense->sharedLeft : Money::zero(), $this->lines));
    }

    /**
     * What tells whether a ZIP prepared before is still the one that would be prepared now. All that is
     * written in it is here, and nothing else.
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize([$this->grant, array_map(static fn (GrantVoucherDTO $line): array => [
            $line->expense->entryId,
            $line->expense->paidOn->format('Y-m-d'),
            $line->expense->category,
            $line->expense->concept,
            $line->expense->creditor,
            $line->expense->amount->cents,
            $line->expense->sharedLeft->cents,
            $line->voucher instanceof Voucher,
            $line->voucher?->documentNumber,
            $line->voucher?->issuedOn?->format('Y-m-d'),
            $line->voucher?->issuerTaxId,
            $line->file()?->path,
        ], $this->lines)]));
    }
}
