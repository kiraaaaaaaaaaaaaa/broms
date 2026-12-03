<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Planned task lines under a PAP / activity. No code writes to this table
 * yet; it exists for the Pap::activityTasks() and Task::activityTask()
 * relations.
 */
return new class extends Migration
{
    /**
     * Planned task lines / templates under a PAP activity
     * (Pap::activityTasks() hasMany via pap_id; Task::activityTask() belongsTo
     * via tasks.pap_activity_task_id). The model is an empty stub, so the
     * columns are a minimal, inferred design.
     */
    public function up(): void
    {
        if (Schema::hasTable('pap_activity_tasks')) {
            return;
        }

        Schema::create('pap_activity_tasks', function (Blueprint $table) {
            $table->id();

            $table->foreignId('pap_id')->constrained('paps')->cascadeOnDelete();
            $table->foreignId('pap_activity_id')->nullable()->constrained('pap_activities')->cascadeOnDelete();

            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
        });
    }

    /**
     * Drop the pap_activity_tasks table.
     */
    public function down(): void
    {
        Schema::dropIfExists('pap_activity_tasks');
    }
};
