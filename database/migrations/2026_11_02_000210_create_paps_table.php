<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Core PAP table. The lookup foreign keys restrict deletes, so a fiscal year,
 * division, fund source, program, output category or status in use by a PAP
 * cannot be removed.
 */
return new class extends Migration
{
    /**
     * Programs, Activities and Projects (App\Models\Pap, SoftDeletes).
     *
     * Google Drive columns are NOT created here; they are added by:
     *  - 2026_11_04_060711 (google_drive_folder_id, after fiscal_year_id)
     *  - 2026_11_04_061657 (google_drive_activities_folder_id, google_drive_general_folder_id)
     *  - 2026_11_05_084515 (google_drive_proof_folder_id)
     */
    public function up(): void
    {
        if (Schema::hasTable('paps')) {
            return;
        }

        Schema::create('paps', function (Blueprint $table) {
            $table->id();

            // Required lookups (validated "required|exists:..." in PapController@store).
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->foreignId('division_id')->constrained('divisions')->restrictOnDelete();
            $table->foreignId('fund_source_id')->constrained('fund_sources')->restrictOnDelete();
            $table->foreignId('program_id')->constrained('programs')->restrictOnDelete();
            $table->foreignId('output_category_id')->constrained('output_categories')->restrictOnDelete();

            $table->foreignId('focal_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('pap_code', 100)->unique();
            $table->string('name');
            $table->text('description')->nullable();

            $table->foreignId('status_id')->constrained('pap_statuses')->restrictOnDelete();

            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index('name');
            $table->index('created_at');
        });
    }

    /**
     * Drop the paps table.
     */
    public function down(): void
    {
        Schema::dropIfExists('paps');
    }
};
