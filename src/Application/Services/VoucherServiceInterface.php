<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\ValueObjects\VoucherList;

/**
 * The vouchers of an entry once it is there. They change whatever the state of its fiscal year,
 * approved included, because they change no figure.
 */
interface VoucherServiceInterface
{
    public function of(string $entryId): VoucherList;

    /**
     * Saves them all in place of those there were, so it is refused when they are not the ones that
     * were read any more
     *
     * @param  string  $read  the fingerprint of the vouchers the change was made on
     *
     * @throws EntryNotFoundException
     * @throws EntryRefusedException when they changed meanwhile
     */
    public function save(string $entryId, VoucherList $vouchers, string $read, ?string $actorId): void;
}
