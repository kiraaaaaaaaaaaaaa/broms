<?php

use Database\Seeders\TaskTypePermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds task-types.view / task-types.create / task-types.update. Settings >
 * Task types used to check organization-management.create, so every role
 * that holds that permission today gets all three and nobody loses access.
 * Additive: existing permissions and grants are not renamed or removed.
 * Fresh databases get the same through TaskTypePermissionSeeder.
 */
return new class extends Migration
{
    /**
     * Upsert the permissions (created_at is set only on new rows), then grant
     * them to every role holding GRANTED_WITH plus Super Administrator.
     */
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();

        foreach (TaskTypePermissionSeeder::PERMISSIONS as $name => $description) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['module' => TaskTypePermissionSeeder::MODULE, 'description' => $description, 'updated_at' => $now],
            );

            DB::table('permissions')->where('name', $name)->whereNull('created_at')->update(['created_at' => $now]);
        }

        if (! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('name', array_keys(TaskTypePermissionSeeder::PERMISSIONS))
            ->pluck('id');

        $roleIds = DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.name', TaskTypePermissionSeeder::GRANTED_WITH)
            ->pluck('permission_role.role_id')
            ->merge(DB::table('roles')->where('name', 'Super Administrator')->pluck('id'))
            ->unique();

        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('permission_role')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]);
            }
        }
    }

    /**
     * Remove the three permissions and every role grant of them.
     */
    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $ids = DB::table('permissions')
            ->whereIn('name', array_keys(TaskTypePermissionSeeder::PERMISSIONS))
            ->pluck('id');

        if (Schema::hasTable('permission_role')) {
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        }

        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
