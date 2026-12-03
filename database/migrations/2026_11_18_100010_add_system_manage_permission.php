<?php

use Database\Seeders\SystemManagementPermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the system.manage permission (System mode and first-time setup) and
 * grants it to the Super Administrator and System Administrator roles.
 * Additive: existing grants are not touched. Fresh databases get the same
 * through SystemManagementPermissionSeeder.
 */
return new class extends Migration
{
    /**
     * Upsert the permissions (created_at is set only on new rows), then grant
     * them to the GRANTED_TO roles. insertOrIgnore leaves existing grants alone.
     */
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();

        foreach (SystemManagementPermissionSeeder::PERMISSIONS as $name => $description) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['module' => SystemManagementPermissionSeeder::MODULE, 'description' => $description, 'updated_at' => $now],
            );

            DB::table('permissions')->where('name', $name)->whereNull('created_at')->update(['created_at' => $now]);
        }

        if (! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('name', array_keys(SystemManagementPermissionSeeder::PERMISSIONS))
            ->pluck('id');

        $roleIds = DB::table('roles')
            ->whereIn('name', SystemManagementPermissionSeeder::GRANTED_TO)
            ->pluck('id');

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
     * Remove the permissions and every role grant of them, including grants
     * given later in Settings.
     */
    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $ids = DB::table('permissions')
            ->whereIn('name', array_keys(SystemManagementPermissionSeeder::PERMISSIONS))
            ->pluck('id');

        if (Schema::hasTable('permission_role')) {
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        }

        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
