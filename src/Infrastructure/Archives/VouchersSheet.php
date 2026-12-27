<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Archives;

use Modules\Treasury\Application\DTOs\GrantVoucherDTO;
use Modules\Treasury\Application\DTOs\GrantVouchersDTO;
use Modules\Treasury\Infrastructure\Export\ExportSheet;

/**
 * The list inside the ZIP: which file is of which expense, and which expenses have none. It leaves the
 * association, so it says that a voucher is only a link, never where the link leads.
 */
final class VouchersSheet
{
    private const array COLUMNS = ['file', 'paid_on', 'category', 'concept', 'creditor', 'document', 'issued_on', 'tax_id', 'amount', 'shared', 'there_is'];

    public static function of(GrantVouchersDTO $vouchers): ExportSheet
    {
        return new ExportSheet(
            self::text('sheet'),
            array_map(static fn (string $column): string => self::text('columns.'.$column), self::COLUMNS),
            array_map(static fn (GrantVoucherDTO $line): array => [
                $line->name,
                $line->expense->paidOn,
                $line->expense->category,
                $line->expense->concept,
                $line->expense->creditor,
                $line->voucher?->documentNumber,
                $line->voucher?->issuedOn,
                $line->voucher?->issuerTaxId,
                // Told once for each expense, so the column can be added up
                $line->isFirst ? $line->expense->amount : null,
                $line->isFirst ? $line->expense->sharedLeft : null,
                self::text('there_is.'.match (true) {
                    $line->name !== null => 'file',
                    $line->isOnlyLink() => 'link',
                    $line->expense->lostItsVouchers() => 'forgotten',
                    default => 'nothing',
                }),
            ], $vouchers->lines),
            [[self::text('total'), null, null, null, null, null, null, null, null, $vouchers->shared(), null]],
        );
    }

    private static function text(string $key): string
    {
        return (string) __('treasury::messages.grants.vouchers.'.$key);
    }
}
