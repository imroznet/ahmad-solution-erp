<?php

namespace App\Employees;

use App\Authorization\PermissionCatalog;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the employee permissions on a database that already has roles.
 * The administrator and the super administrator receive them, matching the
 * default set in the catalogue. A fresh migrate finds no roles and leaves
 * the rows to the seeder. Other roles receive nothing until the owner
 * assigns it on the roles screen.
 */
final class EmployeeModuleInstaller
{
    public function install(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $ids = [];

        foreach (PermissionCatalog::permissions() as $definition) {
            if ($definition['group'] !== 'Employees') {
                continue;
            }

            $record = Permission::query()->firstOrNew(['slug' => $definition['slug']]);

            if (! $record->exists) {
                $record->id = $definition['id'];
                $record->name = $definition['name'];
                $record->permission_group = $definition['group'];
                $record->description = $definition['description'];
                $record->save();
            }

            $ids[] = $record->getKey();
        }

        Role::query()
            ->whereIn('slug', ['administrator', 'super-administrator'])
            ->get()
            ->each(function (Role $role) use ($ids): void {
                $role->permissions()->syncWithoutDetaching($ids);
            });
    }
}
