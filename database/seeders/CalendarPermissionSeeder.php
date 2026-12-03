<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\Roles;
use Illuminate\Database\Seeder;

/**
 * calendar.manage: add, edit, move and delete office calendar entries
 * (holidays, meetings, deadlines…) on the Calendar and in Settings > Setup >
 * Office calendar. Granted to both administrator roles (which also pass
 * every gate through Gate::before); assignable to other roles in Roles &
 * permissions. Same rule as the migration
 * 2026_11_21_000210_add_calendar_manage_permission.
 *
 * Reference data: runs on every `php artisan db:seed` (DatabaseSeeder).
 */
class CalendarPermissionSeeder extends Seeder
{
    // MODULE, PERMISSIONS and GRANTED_TO are also read by the migration
    // named above, so both stay in step.
    public const MODULE = 'Calendar';

    public const PERMISSIONS = [
        'calendar.manage' => 'Add, edit, move and delete office calendar entries such as holidays, meetings and deadlines.',
    ];

    public const GRANTED_TO = Roles::ADMIN;

    /**
     * Create or update calendar.manage and add it to both administrator
     * roles, keeping every permission they already have.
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
