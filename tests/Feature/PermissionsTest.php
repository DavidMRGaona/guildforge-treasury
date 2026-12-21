<?php

declare(strict_types=1);

namespace Modules\Treasury\Tests\Feature;

use App\Application\Authorization\Services\PermissionRegistryInterface;
use Modules\Treasury\Application\Authorization\TreasuryPermissions;
use Tests\Support\Modules\ModuleTestCase;

final class PermissionsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'treasury';

    protected bool $autoEnableModule = true;

    public function test_enabling_the_module_registers_its_three_permissions_translated(): void
    {
        $labels = [];

        foreach ($this->app->make(PermissionRegistryInterface::class)->forModule('treasury') as $permission) {
            $labels[$permission->key] = $permission->label;
            $this->assertSame('Tesorería', $permission->group);
            $this->assertNotSame('', (string) $permission->description, $permission->key);
        }

        // The keys the policies check, written out as the core stores them
        $this->assertSame([
            'treasury:treasury.view_any' => 'Ver la tesorería',
            'treasury:treasury.manage' => 'Gestionar la tesorería',
            'treasury:treasury.close' => 'Cerrar y aprobar ejercicios',
        ], $labels);
        $this->assertSame(TreasuryPermissions::ANY, array_keys($labels));
    }

    /**
     * The treasury belongs to the board: an administrator ticks each permission for the roles the
     * association creates, and none is suggested for any role.
     */
    public function test_no_permission_is_suggested_for_any_role(): void
    {
        foreach ($this->app->make(PermissionRegistryInterface::class)->forModule('treasury') as $permission) {
            $this->assertSame([], $permission->defaultRoles, $permission->key);
            $this->assertFalse($permission->adminOnly, $permission->key);
        }
    }
}
