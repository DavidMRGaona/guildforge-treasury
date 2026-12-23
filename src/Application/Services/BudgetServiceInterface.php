<?php

declare(strict_types=1);

namespace Modules\Treasury\Application\Services;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Treasury\Application\DTOs\StartedDraftDTO;
use Modules\Treasury\Domain\Entities\Budget;
use Modules\Treasury\Domain\Enums\BudgetRefusal;
use Modules\Treasury\Domain\Enums\BudgetSource;
use Modules\Treasury\Domain\Exceptions\ActivityNotFoundException;
use Modules\Treasury\Domain\Exceptions\BudgetRefusedException;
use Modules\Treasury\Domain\Exceptions\FiscalYearNotFoundException;
use Modules\Treasury\Domain\ValueObjects\BudgetOwner;
use Modules\Treasury\Domain\ValueObjects\Money;

/**
 * The budgets: that of each fiscal year, which the general assembly approves, and that of each
 * activity, for all it lasts, which the board fixes. What is decided never changes: another version
 * is prepared as a draft, one at a time, and decided the same way. Every change is kept in the
 * history with who made it.
 *
 * Nothing of the budget of a fiscal year changes once the year is closed, nor of that of an
 * activity while it is archived; a draft left behind may still be deleted.
 */
interface BudgetServiceInterface
{
    /**
     * What a draft may start from now; none when it cannot be started
     *
     * @return list<BudgetSource>
     */
    public function sources(BudgetOwner $owner): array;

    /**
     * @throws BudgetRefusedException
     * @throws FiscalYearNotFoundException
     * @throws ActivityNotFoundException
     */
    public function startDraft(BudgetOwner $owner, BudgetSource $source, ?string $actorId): StartedDraftDTO;

    /**
     * Writes the draft whole
     *
     * @param  array<string, Money>  $amounts  what is expected, by category; one left out has no line
     * @param  string  $read  the fingerprint() of the draft the change was made on
     *
     * @throws BudgetRefusedException
     * @throws InvalidArgumentException when an amount is below zero or past the cap
     */
    public function saveDraft(BudgetOwner $owner, array $amounts, string $read, ?string $actorId): Budget;

    /**
     * @param  string  $read  as in saveDraft()
     *
     * @throws BudgetRefusedException when there is none, or it is not the one that was read
     */
    public function deleteDraft(BudgetOwner $owner, string $read, ?string $actorId): void;

    /**
     * The general assembly approved the draft of a fiscal year, as it was read
     *
     * @param  string  $minutes  where it is written down
     * @param  string  $read  as in saveDraft()
     *
     * @throws BudgetRefusedException
     * @throws InvalidArgumentException when it does not say the minutes, or they are too long
     */
    public function approve(string $fiscalYearId, DateTimeImmutable $assemblyOn, string $minutes, string $read, ?string $actorId): Budget;

    /**
     * The board fixes the draft of an activity, as it was read
     *
     * @param  string  $read  as in saveDraft()
     *
     * @throws BudgetRefusedException
     */
    public function fix(string $activityId, string $read, ?string $actorId): Budget;

    /**
     * What tells whether a budget changed since it was read, the names of its categories included
     */
    public function fingerprint(Budget $budget): string;

    /**
     * Why nothing of it can be written now, if nothing can
     *
     * @throws FiscalYearNotFoundException
     * @throws ActivityNotFoundException
     */
    public function refusal(BudgetOwner $owner): ?BudgetRefusal;
}
