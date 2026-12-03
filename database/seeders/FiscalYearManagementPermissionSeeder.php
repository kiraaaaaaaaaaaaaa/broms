<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * fiscal-year-management.* permissions (Fiscal years page). The list
 * page checks .view; the add / edit routes are behind
 * organization-management.update (routes/web.php).
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 */
class FiscalYearManagementPermissionSeeder extends Seeder
{
    /**
     * Create or update the permissions and add them to Super Administrator
     * when that role already exists (RoleSeeder covers a fresh database).
     */
    public function run(): void
    {
        $permissions = [
            [
                'name' => 'fiscal-year-management.view',
                'module' => 'Fiscal Year Management',
                'description' => 'View fiscal year records.',
            ],
            [
                'name' => 'fiscal-year-management.create',
                'module' => 'Fiscal Year Management',
                'description' => 'Create fiscal year records.',
            ],
            [
                'name' => 'fiscal-year-management.update',
                'module' => 'Fiscal Year Management',
                'description' => 'Edit, activate, and close fiscal years.',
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

        $superAdmin = Role::where('name', 'Super Administrator')->first();

        if ($superAdmin) {
            $permissionIds = Permission::whereIn(
                'name',
                array_column($permissions, 'name')
            )->pluck('id');

            $superAdmin->permissions()->syncWithoutDetaching($permissionIds);
        }
    }
}