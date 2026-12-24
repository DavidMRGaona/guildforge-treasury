<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use DateTimeImmutable;
use Modules\Treasury\Domain\ValueObjects\Accounts\AnnualAccounts;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;

interface AnnualAccountsRepositoryInterface
{
    /**
     * What a year was closed with; null while it is open
     */
    public function of(string $fiscalYearId): ?AnnualAccounts;

    /**
     * An empty one when nobody wrote it
     */
    public function reportOf(string $fiscalYearId): AnnualReport;

    public function saveReport(string $fiscalYearId, AnnualReport $report): void;

    public function close(string $fiscalYearId, AnnualAccounts $accounts, ?string $actorId): void;

    /**
     * Its figures go; its report stays
     */
    public function reopen(string $fiscalYearId): void;

    public function approve(string $fiscalYearId, DateTimeImmutable $assemblyOn, string $minutes, ?string $actorId): void;

    /**
     * With its year
     */
    public function forget(string $fiscalYearId): void;
}
