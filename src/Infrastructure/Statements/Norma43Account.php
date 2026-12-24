<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Statements;

use Modules\Treasury\Domain\Enums\StatementProblem;
use Modules\Treasury\Domain\Exceptions\StatementUnreadableException;
use Modules\Treasury\Domain\ValueObjects\Iban;
use Modules\Treasury\Domain\ValueObjects\Statement;

/**
 * One of the accounts of a Norma 43 file. What is wrong with it is only told when it is asked for:
 * another account of the same file is none the worse.
 */
final readonly class Norma43Account
{
    /**
     * @param  string  $number  bank, branch and account, eighteen digits: an IBAN without its control ones
     */
    public function __construct(
        #[\SensitiveParameter] private string $number,
        private Statement $statement,
        private ?StatementProblem $problem = null,
    ) {}

    /**
     * @throws StatementUnreadableException when it does not square or is not in euros
     */
    public function statement(): Statement
    {
        return $this->problem instanceof StatementProblem ? throw StatementUnreadableException::because($this->problem) : $this->statement;
    }

    public function isOf(Iban $iban): bool
    {
        // ES, control digits, bank (4), branch (4), control digits (2) and account (10)
        return str_starts_with($iban->value, 'ES') && substr($iban->value, 4, 8).substr($iban->value, 14) === $this->number;
    }

    public function isSameAs(self $other): bool
    {
        return $this->number === $other->number;
    }

    /**
     * Its last digits, to tell it to people
     */
    public function ending(): string
    {
        return substr($this->number, -4);
    }

    /**
     * With what comes after it in the file of the same account
     */
    public function followedBy(self $next): self
    {
        return new self($this->number, Norma43File::join($this->statement, $next->statement), $this->problem ?? $next->problem);
    }
}
