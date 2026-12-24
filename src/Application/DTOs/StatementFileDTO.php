<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\ValueObjects\StatementColumns;

/**
 * A file of the bank to import in an account, and what somebody has said of it
 */
final readonly class StatementFileDTO
{
    /**
     * @param  string  $path  a local file, deleted by whoever uploaded it
     * @param  StatementColumns|null  $columns  those of its sheet; null for the ones the account remembers
     * @param  int|null  $fileAccount  which of StatementOutlineDTO::$fileAccounts it is of
     * @param  list<int>  $others  rows that say the same as a line already imported and are another movement
     */
    public function __construct(
        public string $accountId,
        public string $path,
        public ?StatementColumns $columns = null,
        public ?int $fileAccount = null,
        public array $others = [],
    ) {}
}
