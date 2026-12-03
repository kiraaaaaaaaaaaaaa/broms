<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit trail of actions taken on a task (action name plus JSON details),
 * used for the task's history.
 */
return new class extends Migration
{
    /**
     * Create the task_activity_logs table unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('task_activity_logs')) {
            return;
        }

        // TaskActivityLog sets $timestamps = false; created_at defaults to now.
        Schema::create('task_activity_logs', function (Blueprint $table) {
            $table->id();

            $table->foreignId('task_id')
                ->constrained('tasks')
                ->cascadeOnDelete();

            // Null for liaison (QR, unauthenticated) actions.
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // e.g. Created, Workflow Group Forwarded, Submitted for Review,
            // Reviewer Status Updated, Task Completed, Reassigned.
            $table->string('action', 100);

            $table->json('details')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['task_id', 'action']);
            $table->index(['task_id', 'created_at']);
        });
    }

    /**
     * Drop the task_activity_logs table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_activity_logs');
    }
};
