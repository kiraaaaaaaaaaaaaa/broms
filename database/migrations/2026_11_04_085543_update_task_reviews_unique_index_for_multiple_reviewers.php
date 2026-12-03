<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a workflow group have several reviewers: replaces the unique
 * (task_id, review_order) index named 'task_id' with a unique
 * (task_id, review_order, reviewer_id) index. Each step checks the current
 * indexes first, so the migration can be re-run safely.
 */
return new class extends Migration
{
    /**
     * Current index names on task_reviews (read fresh before each change).
     */
    private function indexNames(): array
    {
        return array_column(Schema::getIndexes('task_reviews'), 'name');
    }

    /**
     * Swap the single-reviewer unique index for the per-reviewer one.
     */
    public function up(): void
    {
        // Preserve an index for the task_id foreign key (the unique index
        // dropped below was the one covering it).
        if (! in_array('task_reviews_task_id_index', $this->indexNames(), true)) {
            Schema::table('task_reviews', function (Blueprint $table) {
                $table->index('task_id', 'task_reviews_task_id_index');
            });
        }

        // Remove the old one-reviewer-per-step unique constraint.
        if (in_array('task_id', $this->indexNames(), true)) {
            Schema::table('task_reviews', function (Blueprint $table) {
                $table->dropUnique('task_id');
            });
        }

        // Allow multiple reviewers in the same workflow step.
        if (! in_array('task_review_unique_reviewer_per_step', $this->indexNames(), true)) {
            Schema::table('task_reviews', function (Blueprint $table) {
                $table->unique(
                    ['task_id', 'review_order', 'reviewer_id'],
                    'task_review_unique_reviewer_per_step'
                );
            });
        }
    }

    /**
     * Restore the single-reviewer unique index and drop the extra task_id index.
     */
    public function down(): void
    {
        // Note: restoring unique(task_id, review_order) fails once a
        // review group has several reviewers.
        if (in_array('task_review_unique_reviewer_per_step', $this->indexNames(), true)) {
            Schema::table('task_reviews', function (Blueprint $table) {
                $table->dropUnique('task_review_unique_reviewer_per_step');
            });
        }

        if (! in_array('task_id', $this->indexNames(), true)) {
            Schema::table('task_reviews', function (Blueprint $table) {
                $table->unique(['task_id', 'review_order'], 'task_id');
            });
        }

        if (in_array('task_reviews_task_id_index', $this->indexNames(), true)) {
            Schema::table('task_reviews', function (Blueprint $table) {
                $table->dropIndex('task_reviews_task_id_index');
            });
        }
    }
};
