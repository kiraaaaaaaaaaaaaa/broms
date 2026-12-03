<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Personal to-dos and sticky notes for the "My Work" workspace.
 *
 * These rows are private to their owner and are NOT part of the official
 * task record. Official workflow status lives on tasks.status_id only.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('personal_todos')) {
            return;
        }

        Schema::create('personal_todos', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            // 'todo' | 'note'
            $table->string('type', 10)->default('todo');

            $table->text('body');
            $table->date('due_date')->nullable();

            // Board column for personal cards:
            // 'open' (Pending column) | 'in_progress' | 'for_review' | 'for_revision' | 'done'
            $table->string('status', 20)->default('open');

            // Notes only: 'manila' | 'sage' | 'sky' | 'rose'
            $table->string('color', 20)->nullable();

            $table->boolean('pinned')->default(false);
            $table->unsignedInteger('position')->default(0);

            $table->foreignId('task_id')
                ->nullable()
                ->constrained('tasks')
                ->nullOnDelete();

            $table->foreignId('document_id')
                ->nullable()
                ->constrained('documents')
                ->nullOnDelete();

            $table->timestamp('done_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'type', 'status']);
            $table->index(['user_id', 'due_date']);
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('personal_todos');
    }
};
