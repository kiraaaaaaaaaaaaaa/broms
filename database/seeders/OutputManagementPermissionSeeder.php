<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * outputs.* permissions: outputs under a program. Checked on the output
 * routes in routes/web.php.
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 */
class OutputManagementPermissionSeeder extends Seeder
{
    /**
     * Create the permissions if missing (firstOrCreate: an existing row keeps
     * its module and description) and add them to Super Administrator when
     * that role already exists.
     */
     public function run(): void
    {
        $permissions = [
            [
                'name' => 'outputs.view',
                'module' => 'Output Management',
                'description' => 'View program outputs',
            ],
            [
                'name' => 'outputs.create',
                'module' => 'Output Management',
                'description' => 'Create program outputs',
            ],
            [
                'name' => 'outputs.update',
                'module' => 'Output Management',
                'description' => 'Update and change output status',
            ],
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(
                ['name' => $permission['name']],
                [
                    'module' => $permission['module'],
                    'description' => $permission['description'],
                ]
            );
        }

        $superAdmin = Role::where('name', 'Super Administrator')->first();

        if ($superAdmin) {
            $permissionIds = Permission::whereIn('name', [
                'outputs.view',
                'outputs.create',
                'outputs.update',
            ])->pluck('id');

            $superAdmin->permissions()->syncWithoutDetaching($permissionIds);
        }
    }
}
