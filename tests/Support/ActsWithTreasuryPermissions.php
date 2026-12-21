<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Support;

use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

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
}
