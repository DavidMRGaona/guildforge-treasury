<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;

/**
 * Accounts that enter the panel and hold only the treasury permissions a test names
 */
trait ActsWithTreasuryPermissions
{
    protected function userWith(string ...$permissionKeys): UserModel
    {
        $role = RoleModel::query()->create(['name' => 'tester_'.uniqid(), 'display_name' => 'Permissions tester']);

        foreach ($permissionKeys as $key) {
            $permission = PermissionModel::query()->firstOrCreate(
                ['key' => $key],
                ['label' => $key, 'resource' => 'treasury', 'action' => 'test', 'module' => 'treasury'],
            );
            $role->permissions()->attach($permission->id);
        }

        // The editor state gives `admin.access`, so the account enters the panel
        $user = UserModel::factory()->editor()->create();
        $user->roles()->attach($role->id);

        return $user;
    }

    /**
     * Takes `treasury.manage` away, as the role editor does. Whoever also had another one still sees
     * the treasury, so only what guards the writing can refuse it.
     */
    protected function stopManaging(UserModel $user): void
    {
        $permission = PermissionModel::query()->where('key', TreasuryPermissions::MANAGE)->sole();

        foreach ($user->roles()->get() as $role) {
            $role->permissions()->detach($permission->id);
        }

        app(AuthorizationServiceInterface::class)->invalidateCache();
    }
}
