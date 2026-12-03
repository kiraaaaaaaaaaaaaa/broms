<?php

use Database\Seeders\CalendarPermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the calendar.manage permission (add, edit, move and delete office
 * calendar entries) and grants it to the Super Administrator and System
 * Administrator roles. Additive: existing grants are not touched. Fresh
 * databases get the same through CalendarPermissionSeeder; other roles can
 * be given it in Settings > Roles & permissions.
 */
return new class extends Migration
{
    /**
     * Upsert the permission (created_at is set only on new rows), then grant
     * it to the GRANTED_TO roles. insertOrIgnore leaves existing grants alone.
     */
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();

        foreach (CalendarPermissionSeeder::PERMISSIONS as $name => $description) {
            DB::table('permissions')->updateOrInsert(
                ['name' => $name],
                ['module' => CalendarPermissionSeeder::MODULE, 'description' => $description, 'updated_at' => $now],
            );

            DB::table('permissions')->where('name', $name)->whereNull('created_at')->update(['created_at' => $now]);
        }

        if (! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('name', array_keys(CalendarPermissionSeeder::PERMISSIONS))
            ->pluck('id');

        $roleIds = DB::table('roles')
            ->whereIn('name', CalendarPermissionSeeder::GRANTED_TO)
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
     * Remove the permission and every role grant of it, including grants
     * given later in Settings.
     */
    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $ids = DB::table('permissions')
            ->whereIn('name', array_keys(CalendarPermissionSeeder::PERMISSIONS))
            ->pluck('id');

        if (Schema::hasTable('permission_role')) {
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        }

        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
