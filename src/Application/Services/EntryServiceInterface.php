<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\EntryDataDTO;
use Modules\Treasury\Application\DTOs\ReversalDataDTO;
use Modules\Treasury\Application\DTOs\ReversalOptionsDTO;
use Modules\Treasury\Domain\Entities\Entry;
use Modules\Treasury\Domain\Enums\EntryRefusal;
use Modules\Treasury\Domain\Exceptions\EntryNotFoundException;
use Modules\Treasury\Domain\Exceptions\EntryRefusedException;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\VoucherList;

/**
 * The entries of the ledger, written by hand. Every write checks the state of the fiscal years
 * once no one else can change them, and leaves its trace in the history.
 */
interface EntryServiceInterface
{
    /**
     * @throws EntryRefusedException when its day is ahead or in no open year, or its account or
     *                               category cannot be used
     * @throws InvalidArgumentException when something in it makes no sense (Entry)
     */
    public function create(EntryDataDTO $data, VoucherList $vouchers, ?string $actorId): Entry;

    /**
     * Saves all its data, so it is refused when the entry is not the one that was read any more.
     * Both the year it is in and the one of its new day have to be open. An account or a category
     * switched off since is kept, but not chosen. A reversal keeps the kind, account and category
     * of what it undoes, whatever the data say.
     *
     * @param  string  $read  the fingerprint of the entry the change was made on
     *
     * @throws EntryNotFoundException
     * @throws EntryRefusedException
     * @throws InvalidArgumentException as create()
     */
    public function update(string $id, EntryDataDTO $data, string $read, ?string $actorId): Entry;

    /**
     * Deletes it with its vouchers; the history keeps all they said
     *
     * @param  string  $read  the fingerprint of the entry as it was read (Entry::fingerprint())
     *
     * @throws EntryNotFoundException
     * @throws EntryRefusedException when its year is not open, a grant does not let it go or somebody
     *                               changed it since
     */
    public function delete(string $id, string $read, ?string $actorId): void;

    /**
     * Undoes an entry of an approved year, whole or in part, with another in the oldest open year.
     * It is refused when what was left of it is not what was read any more: two people would
     * undo the same part twice.
     *
     * @param  Money  $left  what was left to undo when it was read (reversalOptions())
     *
     * @throws EntryNotFoundException
     * @throws EntryRefusedException
     * @throws InvalidArgumentException as create()
     */
    public function reverse(string $id, ReversalDataDTO $data, Money $left, ?string $actorId): Entry;

    /**
     * Shares to a grant, as spent, all that is still of none of some expenses. All of them or none.
     *
     * @param  array<string, Money>  $amounts  what was of none when they were read, by entry: refused
     *                                         when it is not that any more
     *
     * @throws EntryNotFoundException
     * @throws EntryRefusedException
     */
    public function spendOnGrant(string $grantId, array $amounts, ?string $actorId): void;

    /**
     * Several entries already in the ledger settle something pending, each what it is worth until
     * nothing is left
     *
     * @param  array<string, string>  $reads  Entry::fingerprint() of each as it was read, by id
     *
     * @throws EntryNotFoundException
     * @throws EntryRefusedException when one of them does not, and then none does
     */
    public function settlePending(string $pendingId, array $reads, ?string $actorId): void;

    /**
     * Why it cannot be reversed, if it cannot
     *
     * @throws EntryNotFoundException
     */
    public function reversalRefusal(string $id): ?EntryRefusal;

    /**
     * What its reversal may be; null when it is refused
     *
     * @throws EntryNotFoundException
     */
    public function reversalOptions(string $id): ?ReversalOptionsDTO;
}
