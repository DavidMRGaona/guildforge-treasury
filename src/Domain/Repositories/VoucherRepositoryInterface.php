<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\ValueObjects\VoucherList;

interface VoucherRepositoryInterface
{
    public function of(string $entryId): VoucherList;

    /**
     * Stores them in place of those there were. One with an id of this entry is kept and updated;
     * the rest are new, and those left out are deleted. A file none of them has any more is let go
     * of, and is deleted once the change is committed.
     */
    public function replace(string $entryId, VoucherList $vouchers): void;

    /**
     * Those of an entry that leaves the ledger while its payment waits: they wait with it, and no
     * entry has them meanwhile
     *
     * @return int how many
     */
    public function keepFor(string $paymentId, string $entryId): int;

    /**
     * Those that waited with a payment, to the entry it has now
     *
     * @return VoucherList what the entry was given
     */
    public function giveBack(string $paymentId, string $entryId): VoucherList;

    /**
     * Those that wait with a payment
     */
    public function keptWith(string $paymentId): VoucherList;

    /**
     * Deletes those that waited with a payment, and lets go of their files
     *
     * @return array<string, VoucherList> what was deleted, by the entry it was of
     */
    public function dropKept(string $paymentId): array;
}
