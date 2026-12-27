<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use RuntimeException;

/**
 * Some file of the ZIP of a grant could not be read, so there is no ZIP. It is kept with the failed
 * job, so it names the vouchers by their id only.
 */
final class VoucherFilesUnreadableException extends RuntimeException
{
    /**
     * @param  non-empty-list<string>  $voucherIds
     * @param  bool  $isStoreDown  so many failed in a row that the rest were not even tried
     */
    public function __construct(
        public readonly array $voucherIds,
        public readonly bool $isStoreDown,
    ) {
        parent::__construct($isStoreDown ? 'The store of the vouchers does not answer' : count($voucherIds).' files of vouchers could not be read');
    }
}
