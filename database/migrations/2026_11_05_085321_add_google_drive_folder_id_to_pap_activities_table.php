<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Duplicate of 2026_11_04_062304. Kept for migration history; it only
 * adds the column when the earlier migration has not.
 */
return new class extends Migration
{
    /**
     * Add the column only when 2026_11_04_062304 has not already added it.
     */
    public function up(): void
    {
        if (Schema::hasColumn('pap_activities', 'google_drive_folder_id')) {
            return;
        }

        Schema::table('pap_activities', function (Blueprint $table) {
            $table->string('google_drive_folder_id')->nullable();
        });
    }

    /**
     * No-op on purpose (see the note inside).
     */
    public function down(): void
    {
        // The column belongs to 2026_11_04_062304, whose down() drops it.
    }
};
