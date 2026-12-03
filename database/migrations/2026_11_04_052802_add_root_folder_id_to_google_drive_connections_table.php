<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds root_folder_id to the legacy per-user Drive connection (the Drive id
 * of the BROMS root folder). No longer read by the app: 2026_11_04_054539
 * copies it into google_drive_settings.root_folder_id, which
 * GoogleDriveService now uses.
 */
return new class extends Migration
{
    /**
     * Add root_folder_id unless the column already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('google_drive_connections', 'root_folder_id')) {
            return;
        }

        Schema::table('google_drive_connections', function (Blueprint $table) {
            $table->string('root_folder_id')->nullable()->after('google_user_id');
        });
    }

    /**
     * Drop root_folder_id when present.
     */
    public function down(): void
    {
        if (Schema::hasColumn('google_drive_connections', 'root_folder_id')) {
            Schema::table('google_drive_connections', function (Blueprint $table) {
                $table->dropColumn('root_folder_id');
            });
        }
    }
};
