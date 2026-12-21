<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryAccountModel;

/**
 * Treasury accounts are seen with any treasury permission and written with `treasury.manage`, one
 * at a time: there is no bulk deletion
 */
final class TreasuryAccountPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    public function view(UserModel $user, TreasuryAccountModel $account): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function update(UserModel $user, TreasuryAccountModel $account): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function reorder(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function delete(UserModel $user, TreasuryAccountModel $account): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryAccountModel $account): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryAccountModel $account): bool
    {
        return false;
    }
}
