<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Exceptions;

use DomainException;
use Modules\Treasury\Domain\Enums\StatementColumn;
use Modules\Treasury\Domain\Enums\StatementProblem;

/**
 * It says where, never what the file says there
 */
final class StatementUnreadableException extends DomainException
{
    private function __construct(
        public readonly StatementProblem $problem,
        public readonly ?int $row,
        public readonly ?StatementColumn $column,
    ) {
        parent::__construct(sprintf('The bank statement cannot be read (%s)', $problem->value));
    }

    public static function because(StatementProblem $problem, ?int $row = null, ?StatementColumn $column = null): self
    {
        return new self($problem, $row, $column);
    }
}
