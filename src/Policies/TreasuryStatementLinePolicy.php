<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Modules\Treasury\Infrastructure\Persistence\Eloquent\Models\TreasuryStatementLineModel;

/**
 * Only whoever writes the ledger (`treasury.manage`) sees the statements: what the bank writes names
 * people. What is done with a line is an update; it is only deleted with its import.
 */
final class TreasuryStatementLinePolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function view(UserModel $user, TreasuryStatementLineModel $line): bool
    {
        return $this->viewAny($user);
    }

    public function create(UserModel $user): bool
    {
        return false;
    }

    public function update(UserModel $user, TreasuryStatementLineModel $line): bool
    {
        return $this->viewAny($user);
    }

    public function delete(UserModel $user, TreasuryStatementLineModel $line): bool
    {
        return false;
    }

    public function deleteAny(UserModel $user): bool
    {
        return false;
    }

    public function forceDelete(UserModel $user, TreasuryStatementLineModel $line): bool
    {
        return false;
    }

    public function restore(UserModel $user, TreasuryStatementLineModel $line): bool
    {
        return false;
    }
}
