<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task types managed in Settings > Task types: a title, description and
 * category for a kind of task, plus an optional workflow template used for
 * tasks of that type (TaskController offers a choice when it has none).
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('task_types')) Schema::create('task_types', function (Blueprint $table) {
            $table->id();

            $table->string('title');
            $table->text('description')->nullable();
            $table->string('category')->nullable();

            $table->foreignId('workflow_template_id')
                ->nullable()
                ->constrained('workflow_templates')
                ->nullOnDelete();

            $table->boolean('is_active')->default(true);

            $table->timestamps();
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_types');
    }
};
