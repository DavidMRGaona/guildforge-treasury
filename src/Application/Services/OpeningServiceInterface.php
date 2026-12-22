<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use DateTimeImmutable;
use Modules\Treasury\Domain\Entities\Account;
use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;
use Modules\Treasury\Domain\Exceptions\OpeningRefusedException;
use Modules\Treasury\Domain\ValueObjects\Opening;

/**
 * The first fiscal year and its opening: what each account held, the loans, deposits and money
 * held for others still alive, and what was yet to be collected or paid. The only way any of it is
 * opened or changed, always with who does it; it only goes with its year, when that is deleted
 * (FiscalYearServiceInterface::delete()).
 */
interface OpeningServiceInterface
{
    /**
     * The days the first fiscal year may start on, the earliest first; none once there is a year
     *
     * @return list<DateTimeImmutable>
     */
    public function startChoices(): array;

    /**
     * Where the twelve months under way start
     */
    public function yearUnderWay(): DateTimeImmutable;

    /**
     * The accounts whose balance an opening says: the active ones, and those switched off that
     * held money
     *
     * @return list<Account>
     */
    public function accounts(): array;

    /**
     * What the first fiscal year opened with; null while there is none
     */
    public function current(): ?Opening;

    /**
     * Opens the first fiscal year
     *
     * @param  string  $startsOn  one of startChoices(), as Y-m-d
     *
     * @throws FiscalYearRefusedException
     * @throws OpeningRefusedException
     */
    public function openFirstYear(string $startsOn, Opening $opening, ?string $actorId): FiscalYear;

    /**
     * Changes what the first fiscal year opened with, while it is open. What is left out is gone,
     * so it is refused when the opening is not the one that was read any more.
     *
     * @param  string  $read  the fingerprint of the opening the change was made on
     *
     * @throws FiscalYearRefusedException
     * @throws OpeningRefusedException
     */
    public function change(Opening $opening, string $read, ?string $actorId): void;
}
