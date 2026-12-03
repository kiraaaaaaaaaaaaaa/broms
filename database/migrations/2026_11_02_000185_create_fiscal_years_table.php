<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fiscal years that PAPs and budget allocations are filed under; year is
 * unique. Each fiscal year also gets its own Google Drive folder (see the
 * note below).
 */
return new class extends Migration
{
    /**
     * Create the fiscal_years table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('fiscal_years')) {
            Schema::create('fiscal_years', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('year')->unique();
                // google_drive_folder_id is added (after 'year') by
                // 2026_11_04_060711_add_google_drive_folder_ids_to_fiscal_years_and_paps.
                $table->date('start_date');
                $table->date('end_date');
                // Values used in code: Draft, Active, Closed.
                $table->string('status', 20)->default('Draft')->index();
                $table->timestamps();
            });
        }
    }

    /**
     * Drop the fiscal_years table.
     */
    public function down(): void
    {
        Schema::dropIfExists('fiscal_years');
    }
};
