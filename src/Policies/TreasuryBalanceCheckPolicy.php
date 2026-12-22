<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryBalanceCheckModel;

/**
 * Balance checks are seen with any treasury permission, and made and deleted with
 * `treasury.manage`, whoever made them. They are never edited. Whether the fiscal year still lets
 * one be deleted is the service's to say, so somebody with the dialog open is told why.
 */
final class TreasuryBalanceCheckPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    public function view(UserModel $user, TreasuryBalanceCheckModel $check): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function update(UserModel $user, TreasuryBalanceCheckModel $check): bool
    {
        return false;
    }

    public function delete(UserModel $user, TreasuryBalanceCheckModel $check): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryBalanceCheckModel $check): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryBalanceCheckModel $check): bool
    {
        return false;
    }
}
