<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * programs.* permissions (Programs page). The list page checks
 * .view; the add / edit routes are behind organization-management.update
 * (routes/web.php).
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 */
class ProgramManagementPermissionSeeder extends Seeder
{
    /**
     * Create or update the permissions and add them to Super Administrator
     * when that role already exists (RoleSeeder covers a fresh database).
     */
    public function run(): void
    {
        $permissions = [
            [
                'name' => 'programs.view',
                'module' => 'Program Management',
                'description' => 'View program records',
            ],
            [
                'name' => 'programs.create',
                'module' => 'Program Management',
                'description' => 'Create new programs',
            ],
            [
                'name' => 'programs.update',
                'module' => 'Program Management',
                'description' => 'Update and manage program status',
            ],
        ];

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(
                ['name' => $permission['name']],
                [
                    'module' => $permission['module'],
                    'description' => $permission['description'],
                ]
            );
        }

        $superAdmin = Role::where(
            'name',
            'Super Administrator'
        )->first();

        if ($superAdmin) {
            $permissionIds = Permission::whereIn(
                'name',
                [
                    'programs.view',
                    'programs.create',
                    'programs.update',
                ]
            )->pluck('id');

            $superAdmin->permissions()->syncWithoutDetaching(
                $permissionIds
            );
        }
    }
}