<?php

declare(strict_types=1);

namespace Modules\Treasury\Policies;

use App\Infrastructure\Authorization\Policies\AuthorizesWithPermissions;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;

/**
 * Budgets are seen with any treasury permission. With `treasury.manage` the drafts are prepared and
 * that of an activity is fixed; that of a fiscal year, which the general assembly approves, needs
 * `treasury.close`. The service checks what each budget still takes on every write.
 */
final class TreasuryBudgetPolicy
{
    use AuthorizesWithPermissions;

    public function viewAny(UserModel $user): bool
    {
        return $this->authorizeAny($user, TreasuryPermissions::ANY);
    }

    /**
     * As a file, with all its versions
     */
    public function exportAny(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::VIEW_ANY);
    }

    /**
     * To prepare a draft, and to delete it
     */
    public function draft(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function fix(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::MANAGE);
    }

    public function approve(UserModel $user): bool
    {
        return $this->authorize($user, TreasuryPermissions::CLOSE);
    }
}
