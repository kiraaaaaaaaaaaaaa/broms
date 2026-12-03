<?php

use App\Services\Impersonation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds users.impersonate ("Act as" another user) and grants it to the
 * Super Administrator and System Administrator roles. Additive: existing
 * grants are not touched. Fresh databases get the same through
 * PermissionSeeder + RoleSeeder.
 */
return new class extends Migration
{
    /** Roles that receive the permission on migrate. */
    private const GRANTED_TO = ['Super Administrator', 'System Administrator'];

    /**
     * Upsert users.impersonate (created_at is set only on a new row), then
     * grant it to the GRANTED_TO roles. insertOrIgnore leaves existing grants
     * alone.
     */
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $now = now();

        DB::table('permissions')->updateOrInsert(
            ['name' => Impersonation::PERMISSION],
            ['module' => 'User Management', 'description' => Impersonation::PERMISSION_DESCRIPTION, 'updated_at' => $now],
        );

        DB::table('permissions')->where('name', Impersonation::PERMISSION)->whereNull('created_at')->update(['created_at' => $now]);

        if (! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('name', Impersonation::PERMISSION)->value('id');

        foreach (DB::table('roles')->whereIn('name', self::GRANTED_TO)->pluck('id') as $roleId) {
            DB::table('permission_role')->insertOrIgnore([
                'permission_id' => $permissionId,
                'role_id' => $roleId,
            ]);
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

        $ids = DB::table('permissions')->where('name', Impersonation::PERMISSION)->pluck('id');

        if (Schema::hasTable('permission_role')) {
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        }

        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
