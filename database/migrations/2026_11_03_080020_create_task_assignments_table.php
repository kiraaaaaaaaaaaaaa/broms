<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Users assigned to a task (the primary assignee and any others), one row per
 * (task, user). Rows are removed with their task or user.
 */
return new class extends Migration
{
    /**
     * Create the task_assignments table unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('task_assignments')) {
            return;
        }

        // TaskAssignment sets $timestamps = false; assigned_at is cast as
        // datetime but never written by code, so it defaults to now.
        Schema::create('task_assignments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('task_id')
                ->constrained('tasks')
                ->cascadeOnDelete();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            // 'Primary' or 'Assignee'.
            $table->string('assignment_role', 30)->default('Assignee');

            $table->foreignId('assigned_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('assigned_at')->useCurrent();

            // TaskController::update uses updateOrCreate on (task_id, user_id).
            $table->unique(['task_id', 'user_id']);
        });
    }

    /**
     * Drop the task_assignments table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_assignments');
    }
};
