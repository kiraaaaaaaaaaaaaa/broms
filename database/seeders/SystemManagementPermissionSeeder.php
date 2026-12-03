<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * system.manage: Settings > System mode (Demo / Production) and the
 * first-time setup wizard. Granted to both administrator roles (which also
 * pass every gate through Gate::before); assignable to other roles in
 * Roles & permissions.
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 * MODULE, PERMISSIONS and GRANTED_TO are also read by the migration
 * 2026_11_18_100010_add_system_manage_permission.
 */
class SystemManagementPermissionSeeder extends Seeder
{
    public const MODULE = 'System';

    public const PERMISSIONS = [
        'system.manage' => 'Switch between Demo and Production mode and run the first-time setup.',
    ];

    public const GRANTED_TO = ['Super Administrator', 'System Administrator'];

    /**
     * Create or update system.manage and add it to both administrator roles,
     * keeping every permission they already have.
     */
    public function run(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            Permission::updateOrCreate(
                ['name' => $name],
                ['module' => self::MODULE, 'description' => $description],
            );
        }

        $ids = Permission::whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');

        Role::whereIn('name', self::GRANTED_TO)->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($ids));
    }
}
