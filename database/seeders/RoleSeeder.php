<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the standard roles and their permission matrix.
 * Run after every *PermissionSeeder so all permissions exist.
 *
 * "Super Administrator" and "System Administrator" also bypass every
 * gate through Gate::before (AppServiceProvider::ADMIN_ROLES).
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 * It sync()s each standard role to the matrix below, so running it again
 * removes permissions added to these roles by hand; custom roles are not
 * touched.
 */
class RoleSeeder extends Seeder
{
    /** Read-only access to reference data (fund sources, programs, etc.). */
    private const REFERENCE_VIEW = [
        'organization-management.view',
        'fiscal-year-management.view',
        'fund-sources.view',
        'programs.view',
        'outputs.view',
        'workflow-templates.view',
    ];

    /**
     * Create or update each standard role and set its permissions: '*' means
     * every permission that exists at that moment. is_system is written only
     * when the roles table has that column.
     */
    public function run(): void
    {
        $roles = [
            'Super Administrator' => [
                'description' => 'Full access to every module. Bypasses all permission checks.',
                'is_system' => true,
                'permissions' => '*',
            ],
            'System Administrator' => [
                'description' => 'Manages users, roles, reference data and system settings.',
                'is_system' => true,
                'permissions' => '*',
            ],
            'Sector Head' => [
                'description' => 'Heads a sector (office). Oversees all PAPs, activities, tasks and documents in the sector.',
                'is_system' => false,
                'permissions' => array_merge(self::REFERENCE_VIEW, [
                    'user-management.view',
                    'paps.view', 'paps.create', 'paps.update', 'paps.delete',
                    'activities.view', 'activities.create', 'activities.update', 'activities.delete',
                    'tasks.view', 'tasks.create', 'tasks.update', 'tasks.delete', 'tasks.review',
                    'documents.view', 'documents.create', 'documents.update', 'documents.delete',
                    'reports.view',
                    'audit.view',
                ]),
            ],
            'Division Head' => [
                'description' => 'Heads a division. Manages the division\'s PAPs, activities, tasks and documents.',
                'is_system' => false,
                'permissions' => array_merge(self::REFERENCE_VIEW, [
                    'user-management.view',
                    'paps.view', 'paps.create', 'paps.update',
                    'activities.view', 'activities.create', 'activities.update', 'activities.delete',
                    'tasks.view', 'tasks.create', 'tasks.update', 'tasks.delete', 'tasks.review',
                    'documents.view', 'documents.create', 'documents.update', 'documents.delete',
                    'reports.view',
                    'audit.view',
                ]),
            ],
            'Supervisor' => [
                'description' => 'Supervises a section. Assigns and reviews tasks and manages activities.',
                'is_system' => false,
                'permissions' => array_merge(self::REFERENCE_VIEW, [
                    'paps.view',
                    'activities.view', 'activities.create', 'activities.update',
                    'tasks.view', 'tasks.create', 'tasks.update', 'tasks.review',
                    // documents.delete: a Supervisor heads a section, and most
                    // entries are logged at section level. DocumentPolicy
                    // still limits deletion to documents their own section
                    // owns, and deleteBlocker() to ones not yet routed.
                    'documents.view', 'documents.create', 'documents.update', 'documents.delete',
                    'reports.view',
                ]),
            ],
            'Staff' => [
                'description' => 'Works on assigned tasks and registers documents.',
                'is_system' => false,
                'permissions' => [
                    'paps.view',
                    'activities.view',
                    'tasks.view', 'tasks.create',
                    'documents.view', 'documents.create',
                ],
            ],
            'Reviewer' => [
                'description' => 'Reviews tasks routed to them by a workflow.',
                'is_system' => false,
                'permissions' => [
                    'paps.view',
                    'activities.view',
                    'tasks.view', 'tasks.review',
                    'documents.view',
                ],
            ],
        ];

        $hasIsSystem = Schema::hasColumn('roles', 'is_system');

        foreach ($roles as $name => $definition) {
            $attributes = ['description' => $definition['description']];

            if ($hasIsSystem) {
                $attributes['is_system'] = $definition['is_system'];
            }

            $role = Role::updateOrCreate(['name' => $name], $attributes);

            $permissionIds = $definition['permissions'] === '*'
                ? Permission::pluck('id')
                : Permission::whereIn('name', $definition['permissions'])->pluck('id');

            $role->permissions()->sync($permissionIds);
        }
    }
}
