<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Permission groups not covered by the *ManagementPermissionSeeder classes.
 * The fund-sources.*, programs.* and outputs.* groups are seeded by
 * FundSourceManagementPermissionSeeder, ProgramManagementPermissionSeeder
 * and OutputManagementPermissionSeeder.
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 */
class PermissionSeeder extends Seeder
{
    public const PERMISSIONS = [
        // "Act as" another user (App\Services\Impersonation). RoleSeeder
        // gives it to both administrator roles; it only works for them.
        'User Management' => [
            'users.impersonate' => 'Act as another user to see and do what they can (administrators only; every visit is logged).',
        ],
        'PAP Management' => [
            'paps.view' => 'View programs, activities and projects (PAPs).',
            'paps.create' => 'Create PAPs.',
            'paps.update' => 'Edit PAPs and change their status.',
            'paps.delete' => 'Delete PAPs.',
        ],
        'Activity Management' => [
            'activities.view' => 'View PAP activities.',
            'activities.create' => 'Create PAP activities.',
            'activities.update' => 'Edit PAP activities and change their status.',
            'activities.delete' => 'Delete PAP activities.',
        ],
        'Task Management' => [
            'tasks.view' => 'View tasks.',
            'tasks.create' => 'Create tasks and submit outputs.',
            'tasks.update' => 'Edit and reassign tasks.',
            'tasks.delete' => 'Delete tasks.',
            'tasks.review' => 'Review, return and complete tasks routed for review.',
        ],
        'Document Management' => [
            'documents.view' => 'View registered documents.',
            'documents.create' => 'Register and upload documents.',
            'documents.update' => 'Edit document details and upload new versions.',
            'documents.delete' => 'Delete documents.',
        ],
        'Reports' => [
            'reports.view' => 'View and export reports.',
        ],
        'Google Drive' => [
            'google-drive.manage' => 'Connect Google Drive and manage folders.',
        ],
        'Audit Trail' => [
            'audit.view' => 'View audit and activity logs.',
        ],
    ];

    /**
     * Create or update every permission under its module and add them all to
     * Super Administrator when that role already exists.
     */
    public function run(): void
    {
        $names = [];

        foreach (self::PERMISSIONS as $module => $permissions) {
            foreach ($permissions as $name => $description) {
                Permission::updateOrCreate(
                    ['name' => $name],
                    ['module' => $module, 'description' => $description]
                );

                $names[] = $name;
            }
        }

        $superAdmin = Role::where('name', 'Super Administrator')->first();

        if ($superAdmin) {
            $superAdmin->permissions()->syncWithoutDetaching(
                Permission::whereIn('name', $names)->pluck('id')
            );
        }
    }
}
