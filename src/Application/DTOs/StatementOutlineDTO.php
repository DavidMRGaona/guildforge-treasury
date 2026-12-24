<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\StatementFormat;
use Modules\Treasury\Domain\ValueObjects\StatementColumns;

/**
 * What a file is, before anything of it is imported
 */
final readonly class StatementOutlineDTO
{
    /**
     * @param  StatementColumns|null  $columns  those of its sheet: remembered, or else proposed
     * @param  bool  $areRemembered  whether somebody chose them before for the account
     * @param  array<int, list<string>>  $headers  the rows that may be the header of its table, by number, with their texts
     * @param  int|null  $headerRow  the one the columns are in
     * @param  list<string>  $fileAccounts  the last digits of those it may be of, when it is not known that it is of this one
     */
    public function __construct(
        public StatementFormat $format,
        public ?StatementColumns $columns = null,
        public bool $areRemembered = false,
        public array $headers = [],
        public ?int $headerRow = null,
        public array $fileAccounts = [],
    ) {}

    public function isSheet(): bool
    {
        return $this->format !== StatementFormat::Norma43;
    }
}
