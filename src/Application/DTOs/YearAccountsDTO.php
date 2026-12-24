<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\DTOs;

use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;

/**
 * The accounts of a fiscal year with their report: what it was closed with, or what it would be
 * closed with now while it is open
 */
final readonly class YearAccountsDTO
{
    public function __construct(
        public FiscalYear $year,
        public AnnualAccounts $accounts,
        public AnnualReport $report,
    ) {}

    /**
     * What tells whether anything of it is another thing since it was read
     */
    public function fingerprint(): string
    {
        return hash('sha256', $this->accounts->fingerprint().$this->report->fingerprint());
    }
}
