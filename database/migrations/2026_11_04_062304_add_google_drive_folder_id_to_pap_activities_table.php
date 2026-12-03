<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores the Drive folder id of each activity (under the PAP's Activities
 * folder). 2026_11_05_085321 adds the same column; whichever runs first
 * creates it and the other is skipped by its hasColumn guard.
 */
return new class extends Migration
{
    /**
     * Add google_drive_folder_id unless the column already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('pap_activities', 'google_drive_folder_id')) {
            return;
        }

        Schema::table('pap_activities', function (Blueprint $table) {
            $table->string('google_drive_folder_id')
                ->nullable()
                ->after('pap_id');
        });
    }

    /**
     * Drop google_drive_folder_id when present.
     */
    public function down(): void
    {
        if (Schema::hasColumn('pap_activities', 'google_drive_folder_id')) {
            Schema::table('pap_activities', function (Blueprint $table) {
                $table->dropColumn('google_drive_folder_id');
            });
        }
    }
};
