<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Entities;

/**
 * That an entry of the ledger, alone or with others, says what a line of the bank says
 */
final readonly class StatementMatch
{
    /**
     * @param  string  $accountId  the one of the line: a transfer has one in each of its two accounts
     * @param  bool  $isEntered  whether the entry was written from the line
     * @param  string|null  $matchedBy  null when it was matched by itself
     */
    public function __construct(
        public string $id,
        public string $lineId,
        public string $entryId,
        public string $accountId,
        public bool $isEntered,
        public ?string $matchedBy,
    ) {}
}
