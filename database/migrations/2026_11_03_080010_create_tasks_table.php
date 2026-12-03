<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tasks: work items under a PAP (or, since 2026_11_20_020000, General tasks
 * with no PAP), assigned to users and routed through a review workflow.
 * Soft-deleted. task_code is added later by 2026_11_20_000110.
 */
return new class extends Migration
{
    /**
     * Create the tasks table unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('tasks')) {
            return;
        }

        // NOTE: task_type_id is added later by
        // 2026_11_10_024030_add_task_type_id_to_tasks_table (after id).
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();

            // Plain indexed columns with no FK constraints, even though paps /
            // pap_activities / pap_activity_tasks are created by earlier
            // migrations. pap_id is made nullable by 2026_11_20_020000.
            $table->unsignedBigInteger('pap_id')->index();
            $table->unsignedBigInteger('pap_activity_id')->nullable()->index();
            $table->unsignedBigInteger('pap_activity_task_id')->nullable()->index();

            // Copied from task_types.title on create/update.
            $table->string('title', 255);
            $table->text('description')->nullable();

            // Primary assignee.
            $table->foreignId('assigned_to')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('status_id')
                ->nullable()
                ->constrained('task_statuses')
                ->nullOnDelete();

            // Low, Normal, High, Urgent (validated in TaskController).
            $table->string('priority', 20)->default('Normal');

            $table->date('start_date')->nullable();
            $table->date('due_date')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->string('external_link', 2048)->nullable();

            // bin2hex(random_bytes(32)) => 64 chars; liaison QR URL token.
            $table->string('qr_review_token', 64)->nullable()->unique();

            $table->foreignId('workflow_template_id')
                ->nullable()
                ->constrained('workflow_templates')
                ->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index('due_date');
            $table->index('start_date');
            $table->index('priority');
        });
    }

    /**
     * Drop the tasks table.
     */
    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
