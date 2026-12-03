<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Drive file ID of each task attachment. TaskController reads it to
 * download and preview the file from Drive.
 */
return new class extends Migration
{
    /**
     * Add the nullable column after file_path; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('task_attachments', 'google_drive_file_id')) {
            return;
        }

        Schema::table('task_attachments', function (Blueprint $table) {
            $table->string('google_drive_file_id', 255)
                ->nullable()
                ->after('file_path');
        });
    }

    /**
     * Drop the column if present.
     */
    public function down(): void
    {
        if (Schema::hasColumn('task_attachments', 'google_drive_file_id')) {
            Schema::table('task_attachments', function (Blueprint $table) {
                $table->dropColumn('google_drive_file_id');
            });
        }
    }
};
