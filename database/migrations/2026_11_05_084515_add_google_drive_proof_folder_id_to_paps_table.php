<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Drive ID of the PAP's "Proof of Liaison" folder. GoogleDriveService
 * creates the folder on first use and stores the ID here so later uploads
 * reuse it.
 */
return new class extends Migration
{
    /**
     * Add the nullable column; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('paps', 'google_drive_proof_folder_id')) {
            return;
        }

        Schema::table('paps', function (Blueprint $table) {
            $table->string('google_drive_proof_folder_id')->nullable();
        });
    }

    /**
     * Drop the column if present.
     */
    public function down(): void
    {
        if (Schema::hasColumn('paps', 'google_drive_proof_folder_id')) {
            Schema::table('paps', function (Blueprint $table) {
                $table->dropColumn('google_drive_proof_folder_id');
            });
        }
    }
};
