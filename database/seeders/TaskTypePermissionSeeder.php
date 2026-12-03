<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * task-types.*: Settings > Task types. Before these existed every task-types
 * route checked organization-management.create, so each role that holds
 * that permission also gets these three (same rule as the migration
 * 2026_11_19_000310_add_task_type_permissions). Administrators pass every
 * gate through Gate::before anyway. See docs/PERMISSIONS.md.
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 */
class TaskTypePermissionSeeder extends Seeder
{
    public const MODULE = 'Task Type Management';

    public const PERMISSIONS = [
        'task-types.view' => 'View the list of task types.',
        'task-types.create' => 'Add new task types.',
        'task-types.update' => 'Edit task types and deactivate them.',
    ];

    /** Roles holding this permission get every task-types.* permission. */
    public const GRANTED_WITH = 'organization-management.create';

    /**
     * Create or update the task-types.* permissions and add them to Super
     * Administrator and to every role that holds GRANTED_WITH.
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

        Role::query()
            ->where('name', 'Super Administrator')
            ->orWhereHas('permissions', fn ($query) => $query->where('name', self::GRANTED_WITH))
            ->get()
            ->each(fn (Role $role) => $role->permissions()->syncWithoutDetaching($ids));
    }
}
