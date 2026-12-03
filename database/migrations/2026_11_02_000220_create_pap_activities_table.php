<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Activities planned under a PAP. Rows are removed when their PAP row is
 * hard-deleted (pap_id cascades).
 */
return new class extends Migration
{
    /**
     * PAP activities (App\Models\PapActivity, SoftDeletes).
     *
     * google_drive_folder_id is NOT created here; it is added by
     * 2026_11_04_062304 (after pap_id).
     */
    public function up(): void
    {
        if (Schema::hasTable('pap_activities')) {
            return;
        }

        Schema::create('pap_activities', function (Blueprint $table) {
            $table->id();

            $table->foreignId('pap_id')->constrained('paps')->cascadeOnDelete();

            $table->string('title');
            $table->text('description')->nullable();
            $table->string('location')->nullable();

            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();

            // Validated "nullable|in:1,2,3,4".
            $table->unsignedTinyInteger('quarter')->nullable();

            // Validated "in:Planned,Ongoing,Completed,Cancelled,Deferred".
            $table->string('status', 30)->default('Planned');

            $table->foreignId('focal_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index(['start_date', 'end_date']);
        });
    }

    /**
     * Drop the pap_activities table.
     */
    public function down(): void
    {
        Schema::dropIfExists('pap_activities');
    }
};
