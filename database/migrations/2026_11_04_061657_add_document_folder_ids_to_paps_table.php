<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores the Drive ids of a PAP's "Activities" and "General Documents"
 * subfolders, so GoogleDriveService creates them once and reuses them.
 */
return new class extends Migration
{
    /**
     * Add each column unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('paps', 'google_drive_activities_folder_id')) {
            Schema::table('paps', function (Blueprint $table) {
                $table->string('google_drive_activities_folder_id')
                    ->nullable()
                    ->after('google_drive_folder_id');
            });
        }

        if (! Schema::hasColumn('paps', 'google_drive_general_folder_id')) {
            Schema::table('paps', function (Blueprint $table) {
                $table->string('google_drive_general_folder_id')
                    ->nullable()
                    ->after('google_drive_activities_folder_id');
            });
        }
    }

    /**
     * Drop both columns when present.
     */
    public function down(): void
    {
        foreach (['google_drive_activities_folder_id', 'google_drive_general_folder_id'] as $column) {
            if (Schema::hasColumn('paps', $column)) {
                Schema::table('paps', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
