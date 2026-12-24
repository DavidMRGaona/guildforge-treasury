<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementImportModel;

/**
 * As the lines: with `treasury.manage` alone. An import is never edited, only undone whole.
 */
final class TreasuryStatementImportPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function view(UserModel $user, TreasuryStatementImportModel $import): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(UserModel $user, TreasuryStatementImportModel $import): bool
    {
        return false;
    }

    public function delete(UserModel $user, TreasuryStatementImportModel $import): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryStatementImportModel $import): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryStatementImportModel $import): bool
    {
        return false;
    }
}
