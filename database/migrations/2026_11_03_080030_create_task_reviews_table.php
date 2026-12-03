<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One review record per reviewer per workflow group (review_order) of a task.
 * 2026_11_04_085543 later allows several reviewers in the same group.
 */
return new class extends Migration
{
    /**
     * Create the task_reviews table unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('task_reviews')) {
            return;
        }

        Schema::create('task_reviews', function (Blueprint $table) {
            $table->id();

            $table->foreignId('task_id')
                ->constrained('tasks')
                ->cascadeOnDelete();

            $table->foreignId('reviewer_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // Plain indexed column with no FK constraint, even though
            // workflow_steps is created by an earlier migration
            // (2026_11_03_070030).
            $table->unsignedBigInteger('workflow_step_id')->nullable()->index();

            // Global workflow group order shared with task_routings.review_order.
            $table->unsignedSmallInteger('review_order')->default(1);

            // Pending, Received, Completed, Returned, Not Applicable.
            $table->string('status', 30)->default('Pending');

            $table->text('remarks')->nullable();

            $table->timestamp('received_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('returned_at')->nullable();

            $table->timestamps();

            $table->index(['reviewer_id', 'status']);

            // Legacy one-reviewer-per-group constraint. Its name MUST be
            // 'task_id': 2026_11_04_085543 adds task_reviews_task_id_index,
            // then dropUnique('task_id') and replaces it with
            // (task_id, review_order, reviewer_id).
            $table->unique(['task_id', 'review_order'], 'task_id');
        });
    }

    /**
     * Drop the task_reviews table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_reviews');
    }
};
