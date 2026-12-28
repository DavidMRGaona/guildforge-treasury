<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Enums\PreviousYearStanding;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;

/**
 * The year before the one whose accounts are told, with what it was closed with
 */
final readonly class PreviousAccountsDTO
{
    /**
     * @param  string  $year  its label
     * @param  AnnualAccounts|null  $accounts  none when they are not compared: its standing says why
     */
    public function __construct(
        public string $year,
        public PreviousYearStanding $standing,
        public ?AnnualAccounts $accounts = null,
    ) {}
}
