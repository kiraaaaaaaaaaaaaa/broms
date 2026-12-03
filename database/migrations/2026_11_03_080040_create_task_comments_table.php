<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comments posted on a task. A comment is kept when its author is deleted
 * (user_id is set to null) and removed with its task.
 */
return new class extends Migration
{
    /**
     * Create the task_comments table unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('task_comments')) {
            return;
        }

        Schema::create('task_comments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('task_id')
                ->constrained('tasks')
                ->cascadeOnDelete();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('comment');

            $table->timestamps();
        });
    }

    /**
     * Drop the task_comments table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_comments');
    }
};
