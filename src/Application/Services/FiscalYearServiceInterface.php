<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use Modules\Treasury\Domain\Entities\FiscalYear;
use Modules\Treasury\Domain\Enums\FiscalYearRefusal;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\Exceptions\FiscalYearRefusedException;

/**
 * The fiscal years after the first one (which OpeningServiceInterface opens) and how each goes from
 * open to approved. Closing keeps no copy of the figures and approving keeps no minutes yet: the
 * panel offers neither until both come with the closing of the accounts.
 */
interface FiscalYearServiceInterface
{
    public function hasYears(): bool;

    /**
     * Why the next year cannot be opened now, if it cannot. That the last one is still open or
     * waits for approval is no reason.
     */
    public function nextRefusal(): ?FiscalYearRefusal;

    /**
     * The year openNext() would open, not stored; null when it is refused
     */
    public function next(): ?FiscalYear;

    /**
     * @throws FiscalYearRefusedException
     */
    public function openNext(?string $actorId): FiscalYear;

    /**
     * Years are closed in order, each once every earlier one is approved
     *
     * @throws FiscalYearNotFoundException
     * @throws FiscalYearRefusedException
     */
    public function close(string $id): FiscalYear;

    /**
     * @throws FiscalYearNotFoundException
     * @throws FiscalYearRefusedException
     */
    public function reopen(string $id): FiscalYear;

    /**
     * @throws FiscalYearNotFoundException
     * @throws FiscalYearRefusedException
     */
    public function approve(string $id): FiscalYear;

    /**
     * Why it cannot be deleted, if it cannot: only the last one, while it is open and without
     * entries
     *
     * @throws FiscalYearNotFoundException
     */
    public function deletionRefusal(string $id): ?FiscalYearRefusal;

    /**
     * Deletes a year opened by mistake; the first one goes with all it opened with. The log keeps
     * who did it and which year it was, and nothing of what it held; the history of the opening keeps
     * that.
     *
     * @throws FiscalYearNotFoundException
     * @throws FiscalYearRefusedException
     */
    public function delete(string $id, ?string $actorId): void;
}
