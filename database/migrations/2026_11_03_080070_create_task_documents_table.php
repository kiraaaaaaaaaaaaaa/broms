<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned documents attached to a task (Task::documents()). No code creates
 * rows yet; TaskController reads them and removes them when a task is
 * deleted. Soft-deleted.
 */
return new class extends Migration
{
    /**
     * Create the task_documents table unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('task_documents')) {
            return;
        }

        Schema::create('task_documents', function (Blueprint $table) {
            $table->id();

            $table->foreignId('task_id')
                ->constrained('tasks')
                ->cascadeOnDelete();

            $table->string('document_name', 255);
            $table->text('description')->nullable();

            // task_document_versions is created by a LATER migration;
            // the FKs are added in 2026_11_03_080090.
            $table->unsignedBigInteger('current_version_id')->nullable()->index();
            $table->unsignedBigInteger('approved_version_id')->nullable()->index();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Drop the task_documents table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_documents');
    }
};
