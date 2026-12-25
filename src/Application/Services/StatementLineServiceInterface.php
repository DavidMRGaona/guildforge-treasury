<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use InvalidArgumentException;
use Modules\Treasury\Domain\Enums\DiscardReason;

/**
 * What is done with the lines of the statements
 */
interface StatementLineServiceInterface
{
    /**
     * They need nothing in the ledger. Those dealt with meanwhile are left as they are.
     *
     * @param  list<string>  $ids
     * @return int how many
     *
     * @throws InvalidArgumentException when another reason is not said, or its note is too long
     */
    public function discard(array $ids, DiscardReason $reason, ?string $note, ?string $actorId): int;

    /**
     * Discarded ones wait again
     *
     * @param  list<string>  $ids
     * @return int how many
     */
    public function recover(array $ids): int;

    /**
     * What the bank wrote of the lines nobody has anything to do with any more, and the note of those
     * discarded, in the years already approved: it names people, and says nothing the ledger does not.
     * That of the lines nobody dealt with goes once the next year is approved too.
     *
     * @return int of how many
     */
    public function forgetTexts(): int;
}
