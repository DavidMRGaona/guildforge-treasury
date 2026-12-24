<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Closure;
use Modules\Treasury\Application\DTOs\VoucherDraftDTO;
use Modules\Treasury\Domain\Exceptions\VoucherFileRefusedException;
use Modules\Treasury\Domain\ValueObjects\VoucherFile;
use Modules\Treasury\Domain\ValueObjects\VoucherList;

/**
 * The files of the vouchers in the core's private store. A file is stored before what names it is
 * written, and let go of once nothing does: none is left alone, and none goes before the change
 * that takes it out is committed.
 */
interface VoucherFilesInterface
{
    /** New files in one go: each is sent to the store while whoever saves waits */
    public const int MAX_NEW = 5;

    /**
     * Stores the new files and hands the vouchers over to whoever writes them. When that fails, the
     * files just stored are let go of. Never inside a transaction: the store may take its time.
     *
     * @template T
     *
     * @param  list<VoucherDraftDTO>  $drafts
     * @param  Closure(VoucherList): T  $write
     * @return T
     *
     * @throws VoucherFileRefusedException when a file is not stored, and nothing is written
     */
    public function storing(array $drafts, Closure $write): mixed;

    /**
     * Lets go of a file no voucher names any more, inside the transaction that says so. While
     * impersonating it does nothing: that transaction is undone, and the voucher keeps its file.
     */
    public function release(VoucherFile $file): void;
}
