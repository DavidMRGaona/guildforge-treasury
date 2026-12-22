<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryFiscalYearModel;

/**
 * Fiscal years are seen with any treasury permission, and opened, corrected (the opening of the
 * first one, while it is open) and deleted with `treasury.manage`. The services check the state
 * of the year again on every write.
 */
final class TreasuryFiscalYearPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    public function view(UserModel $user, TreasuryFiscalYearModel $year): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    /**
     * «Corregir la apertura»: the only thing of a year that is edited, and only the first one has it
     */
    public function update(UserModel $user, TreasuryFiscalYearModel $year): bool
    {
        return $year->isFirst() && $year->isOpen() && $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function delete(UserModel $user, TreasuryFiscalYearModel $year): bool
    {
        return $year->isOpen() && $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryFiscalYearModel $year): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryFiscalYearModel $year): bool
    {
        return false;
    }
}
