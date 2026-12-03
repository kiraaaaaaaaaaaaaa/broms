<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Permission;
use Illuminate\Database\Seeder;

/**
 * user-management.* permissions: the user account pages (one per route in
 * routes/web.php).
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 */
class UserManagementPermissionSeeder extends Seeder
{
    /**
     * Create or update the permissions and add them to Super Administrator
     * when that role already exists (RoleSeeder covers a fresh database).
     */
    public function run(): void
    {
        $permissions = [
            [
                'name' => 'user-management.view',
                'module' => 'User Management',
                'description' => 'View user accounts.',
            ],
            [
                'name' => 'user-management.create',
                'module' => 'User Management',
                'description' => 'Create user accounts.',
            ],
            [
                'name' => 'user-management.update',
                'module' => 'User Management',
                'description' => 'Edit user accounts.',
            ],
            [
                'name' => 'user-management.status',
                'module' => 'User Management',
                'description' => 'Activate or deactivate user accounts.',
            ],
        ];

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(
                ['name' => $permission['name']],
                $permission
            );
        }

        $superAdmin = Role::where('name', 'Super Administrator')->first();

        if ($superAdmin) {
            $superAdmin->permissions()->syncWithoutDetaching(
                Permission::whereIn(
                    'name',
                    array_column($permissions, 'name')
                )->pluck('id')
            );
        }
    }
}