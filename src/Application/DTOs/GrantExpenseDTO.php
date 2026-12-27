<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherList;

/**
 * An expense of the account of a grant. Below zero when it is a reversal, which undoes another.
 */
final readonly class GrantExpenseDTO
{
    /**
     * @param  DateTimeImmutable  $paidOn  the day of the ledger, which is when it was paid
     * @param  string|null  $creditor  who was paid
     * @param  Money  $amount  without what of it was money given back
     * @param  Money  $shared  the part of it that is of the grant
     * @param  Money  $sharedLeft  what is left of that part once its reversals are counted; zero for a reversal
     * @param  bool  $isOfActivity  of the one the grant pays for
     * @param  bool  $isReversal  undoes another, whose vouchers say what it was
     * @param  int|null  $forgottenVouchers  how many went at the end of their period, with who was paid; null while it keeps them
     */
    public function __construct(
        public string $entryId,
        public DateTimeImmutable $paidOn,
        public string $concept,
        public string $categoryId,
        public string $category,
        public bool $isPrize,
        public ?string $creditor,
        public VoucherList $vouchers,
        public Money $amount,
        public Money $shared,
        public Money $sharedLeft,
        public bool $isOfActivity,
        public bool $isReversal = false,
        public ?int $forgottenVouchers = null,
    ) {}

    /**
     * Whether it has no voucher because those it had went
     */
    public function lostItsVouchers(): bool
    {
        return $this->vouchers->vouchers === [] && (int) $this->forgottenVouchers > 0;
    }

    /**
     * What it adds to what the activity costs: of one of another activity, only what is of the grant
     */
    public function cost(): Money
    {
        return $this->isOfActivity ? $this->amount : $this->shared;
    }

    /**
     * Whether it says all the account of a grant has to: who was paid, and the number, the day and the
     * issuer of every document
     */
    public function isComplete(): bool
    {
        return $this->creditor !== null && $this->vouchers->vouchers !== [] && array_all(
            $this->vouchers->vouchers,
            static fn (Voucher $voucher): bool => $voucher->documentNumber !== null && $voucher->issuedOn instanceof DateTimeImmutable && $voucher->issuerTaxId !== null,
        );
    }
}
