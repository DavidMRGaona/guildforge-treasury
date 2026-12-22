<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryCategoryModel;

/**
 * Categories are seen with any treasury permission and written with `treasury.manage`, one
 * at a time: there is no bulk deletion
 */
final class TreasuryCategoryPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    public function view(UserModel $user, TreasuryCategoryModel $category): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function update(UserModel $user, TreasuryCategoryModel $category): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function delete(UserModel $user, TreasuryCategoryModel $category): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryCategoryModel $category): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryCategoryModel $category): bool
    {
        return false;
    }
}
