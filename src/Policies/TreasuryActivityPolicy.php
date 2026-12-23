<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryActivityModel;

/**
 * Activities are seen with any treasury permission and written with `treasury.manage`, one at a
 * time. An archived one is only recovered or deleted; the service checks it again.
 */
final class TreasuryActivityPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    public function view(UserModel $user, TreasuryActivityModel $activity): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function update(UserModel $user, TreasuryActivityModel $activity): bool
    {
        return ! $activity->isArchived() && $this->create($user);
    }

    /**
     * To archive one, and to recover it
     */
    public function archive(UserModel $user, TreasuryActivityModel $activity): bool
    {
        return $this->create($user);
    }

    public function delete(UserModel $user, TreasuryActivityModel $activity): bool
    {
        return $this->create($user);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryActivityModel $activity): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryActivityModel $activity): bool
    {
        return false;
    }
}
