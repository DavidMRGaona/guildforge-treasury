<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Archives;

use Modules\Treasury\Application\DTOs\GrantExpenseDTO;
use Modules\Treasury\Application\DTOs\GrantVoucherDTO;
use Modules\Treasury\Application\DTOs\GrantVouchersDTO;
use Modules\Treasury\Application\Services\GrantAccountInterface;
use Modules\Treasury\Domain\Exceptions\GrantNotFoundException;
use Modules\Treasury\Domain\ValueObjects\ArchivedFileName;
use Modules\Treasury\Domain\ValueObjects\Voucher;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;

/**
 * What goes into the ZIP of a grant. From its account, so both tell the same expenses in the same
 * order, but only those that are still of the grant: a reversal and what it undid prove nothing.
 */
final readonly class GrantVouchers
{
    public function __construct(private GrantAccountInterface $accounts) {}

    /**
     * @throws GrantNotFoundException
     */
    public function of(string $grantId): GrantVouchersDTO
    {
        $account = $this->accounts->of($grantId);
        $expenses = array_values(array_filter($account->expenses, static fn (GrantExpenseDTO $expense): bool => $expense->sharedLeft->isPositive()));
        $files = array_sum(array_map(
            static fn (GrantExpenseDTO $expense): int => count(array_filter($expense->vouchers->vouchers, static fn (Voucher $voucher): bool => $voucher->file instanceof VoucherFile)),
            $expenses,
        ));
        $lines = [];
        $place = 0;

        foreach ($expenses as $expense) {
            foreach ($expense->vouchers->vouchers === [] ? [null] : $expense->vouchers->vouchers as $index => $voucher) {
                $name = $voucher?->file instanceof VoucherFile
                    ? ArchivedFileName::of(++$place, $files, $expense->paidOn->format('Y-m-d'), $expense->concept, $voucher->documentNumber, $voucher->file->kind)->value
                    : null;
                $lines[] = new GrantVoucherDTO($expense, $voucher, $index === 0, $name);
            }
        }

        return new GrantVouchersDTO($grantId, $account->grant->label(), $lines);
    }
}
