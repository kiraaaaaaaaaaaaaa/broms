<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores the Drive folder id of each fiscal year (FY {year}) and each PAP, so
 * GoogleDriveService creates those folders once and reuses them.
 */
return new class extends Migration
{
    /**
     * Add each column unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('fiscal_years', 'google_drive_folder_id')) {
            Schema::table('fiscal_years', function (Blueprint $table) {
                $table->string('google_drive_folder_id')
                    ->nullable()
                    ->after('year');
            });
        }

        if (! Schema::hasColumn('paps', 'google_drive_folder_id')) {
            Schema::table('paps', function (Blueprint $table) {
                $table->string('google_drive_folder_id')
                    ->nullable()
                    ->after('fiscal_year_id');
            });
        }
    }

    /**
     * Drop both columns when present.
     */
    public function down(): void
    {
        if (Schema::hasColumn('paps', 'google_drive_folder_id')) {
            Schema::table('paps', function (Blueprint $table) {
                $table->dropColumn('google_drive_folder_id');
            });
        }

        if (Schema::hasColumn('fiscal_years', 'google_drive_folder_id')) {
            Schema::table('fiscal_years', function (Blueprint $table) {
                $table->dropColumn('google_drive_folder_id');
            });
        }
    }
};
