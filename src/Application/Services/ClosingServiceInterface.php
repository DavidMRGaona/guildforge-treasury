<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\PreviousAccountsDTO;
use Modules\Treasury\Application\DTOs\YearAccountsDTO;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Exceptions\AnnualAccountsUnavailableException;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\ValueObjects\AnnualReport;

/**
 * How a fiscal year goes from open to approved, with its annual accounts. Closing it keeps a copy of
 * them, and that copy is what is shown, printed and approved from then on: nothing works a closed
 * year out again. Reopening it throws the copy away and keeps the report and what was left pending.
 *
 * Whoever closes, approves or writes says what they had read (YearAccountsDTO::fingerprint()): it is
 * refused when that is another thing now.
 */
interface ClosingServiceInterface
{
    /**
     * @throws FiscalYearNotFoundException
     * @throws AnnualAccountsUnavailableException when what it was closed with, or the year it starts
     *                                            from, cannot be read; it may still be reopened
     */
    public function show(string $fiscalYearId): YearAccountsDTO;

    /**
     * What the year before was closed with, to tell the accounts of this one next to it: never worked
     * out, so there are none while it is open, out of date or cannot be read. Null for the first year.
     *
     * @throws FiscalYearNotFoundException
     */
    public function previous(string $fiscalYearId): ?PreviousAccountsDTO;

    /**
     * Why it cannot be closed now, if it cannot, whatever its figures say
     *
     * @throws FiscalYearNotFoundException
     */
    public function closingRefusal(string $fiscalYearId): ?FiscalYearRefusal;

    /**
     * Years are closed in order, each once it is over and every earlier one is approved
     *
     * @throws FiscalYearNotFoundException
     * @throws FiscalYearRefusedException
     */
    public function close(string $fiscalYearId, string $read, ?string $actorId): FiscalYear;

    /**
     * While it waits for the general assembly
     *
     * @throws FiscalYearNotFoundException
     * @throws FiscalYearRefusedException
     */
    public function reopen(string $fiscalYearId, ?string $actorId): FiscalYear;

    /**
     * Nothing in it changes again
     *
     * @throws FiscalYearNotFoundException
     * @throws FiscalYearRefusedException
     * @throws InvalidArgumentException when it does not say the minutes, or they are too long
     */
    public function approve(string $fiscalYearId, DateTimeImmutable $assemblyOn, string $minutes, string $read, ?string $actorId): FiscalYear;

    /**
     * Writes the report («memoria») of a year not approved yet
     *
     * @param  string  $read  AnnualReport::fingerprint() of the one that was read
     *
     * @throws FiscalYearNotFoundException
     * @throws FiscalYearRefusedException
     */
    public function saveReport(string $fiscalYearId, AnnualReport $report, string $read, ?string $actorId): void;
}
