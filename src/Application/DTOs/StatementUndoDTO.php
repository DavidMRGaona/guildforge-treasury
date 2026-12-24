<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

/**
 * What undoing an import takes away
 */
final readonly class StatementUndoDTO
{
    /**
     * @param  int  $matched  lines that go with entries of the ledger, which stay there
     * @param  int  $entered  entries written from its lines, which are deleted
     * @param  string  $fingerprint  what tells whether something of it has changed since
     */
    public function __construct(
        public int $lines,
        public int $discarded,
        public int $matched,
        public int $entered,
        public string $fingerprint,
    ) {}
}
