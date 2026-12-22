<?php

declare(strict_types=1);

namespace Modules\Treasury\Domain\Repositories;

use Modules\Treasury\Domain\ValueObjects\CatalogueName;
use Modules\Treasury\Domain\ValueObjects\Money;
use Modules\Treasury\Domain\ValueObjects\Opening;

interface OpeningRepositoryInterface
{
    public function of(string $fiscalYearId): Opening;

    /**
     * Stores it in place of what there was. Categories and pendings it names by an id of this
     * opening are kept and updated; the rest are new, and those left out are deleted.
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
     * Whether a category that is not of this opening has the name, ignoring capitals
     */
    public function nameTakenElsewhere(CatalogueName $name, ?string $fiscalYearId): bool;
}
