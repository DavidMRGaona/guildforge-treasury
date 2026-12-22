<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\ValueObjects\EquityPosition;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;

interface OpeningRepositoryInterface
{
    public function of(string $fiscalYearId): Opening;

    /**
     * Stores it in place of what there was. Categories and pendings it names by an id of this
     * opening are kept and updated, and those left out are deleted; the rest are new, unless there
     * is already a category of that kind and name, which is taken over.
     */
    public function replace(string $fiscalYearId, Opening $opening): void;

    /**
     * Deletes it with the categories it created
     */
    public function forget(string $fiscalYearId): void;

    /**
     * What the account held when the first year started; null when it held nothing
     */
    public function balanceOf(string $accountId): ?Money;

    /**
     * Whether the first year opened with that loan, deposit or money held for others
     */
    public function hasCategory(string $categoryId): bool;

    /**
     * Whether another category keeps this position from having its name, ignoring capitals. A new
     * position takes over a category of its own kind and name that this opening does not have.
     */
    public function nameTakenElsewhere(EquityPosition $position, ?string $fiscalYearId): bool;
}
