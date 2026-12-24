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
}
