<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryPendingModel;

/**
 * What is pending is seen with any treasury permission and written with `treasury.manage`. One of a
 * closing changes while its year is open, and one of the opening is corrected there. The service
 * checks the state of the years again on every write.
 */
final class TreasuryPendingPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    public function view(UserModel $user, TreasuryPendingModel $pending): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function update(UserModel $user, TreasuryPendingModel $pending): bool
    {
        return ! $pending->isOfOpening() && $pending->fiscalYear->isOpen() && $this->create($user);
    }

    public function delete(UserModel $user, TreasuryPendingModel $pending): bool
    {
        return $this->update($user, $pending);
    }

    /**
     * To say which entries settle it, to give it up and to undo that, whatever became of its year
     */
    public function settle(UserModel $user, TreasuryPendingModel $pending): bool
    {
        return $this->create($user);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryPendingModel $pending): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryPendingModel $pending): bool
    {
        return false;
    }
}
