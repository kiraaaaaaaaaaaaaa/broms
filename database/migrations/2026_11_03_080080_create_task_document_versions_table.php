<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uploaded versions of a task document, stored on Google Drive.
 * version_number is unique per document.
 */
return new class extends Migration
{
    /**
     * Create the task_document_versions table unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('task_document_versions')) {
            return;
        }

        Schema::create('task_document_versions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('task_document_id')
                ->constrained('task_documents')
                ->cascadeOnDelete();

            $table->unsignedInteger('version_number')->default(1);

            // Google Drive references.
            $table->string('drive_file_id', 255)->nullable();
            $table->string('drive_folder_id', 255)->nullable();
            $table->string('google_docs_url', 2048)->nullable();

            $table->string('original_name', 255)->nullable();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();

            // No code writes this yet; free-form workflow state.
            $table->string('status', 30)->default('Draft');
            $table->text('revision_remarks')->nullable();

            $table->foreignId('uploaded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();

            $table->timestamps();

            $table->unique(['task_document_id', 'version_number']);
            $table->index('status');
        });
    }

    /**
     * Drop the task_document_versions table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_document_versions');
    }
};
