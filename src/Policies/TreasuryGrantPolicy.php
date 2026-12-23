<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryGrantModel;

/**
 * Grants are seen with any treasury permission and written with `treasury.manage`, one at a time and
 * whatever their status: it may go back. The service checks the rest again.
 */
final class TreasuryGrantPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    public function view(UserModel $user, TreasuryGrantModel $grant): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function update(UserModel $user, TreasuryGrantModel $grant): bool
    {
        return $this->create($user);
    }

    public function delete(UserModel $user, TreasuryGrantModel $grant): bool
    {
        return $this->create($user);
    }

    /**
     * Its account, printed or as a file
     */
    public function exportAny(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::VIEW_ANY);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryGrantModel $grant): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryGrantModel $grant): bool
    {
        return false;
    }
}
