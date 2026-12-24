<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Entities\Entry;

/**
 * What undoing what was done with a line takes away
 */
final readonly class StatementUnmatchDTO
{
    /**
     * @param  Entry|null  $entered  the entry written from it, which is deleted
     * @param  int  $matched  how many entries that were there already are left in the ledger
     * @param  int  $vouchers  those of the one deleted, which go with it
     * @param  bool  $isElsewhere  whether the one deleted also goes with a line of another account
     * @param  string  $fingerprint  what tells whether something of it has changed since
     */
    public function __construct(
        public ?Entry $entered,
        public int $matched,
        public int $vouchers,
        public bool $isElsewhere,
        public string $fingerprint,
    ) {}
}
