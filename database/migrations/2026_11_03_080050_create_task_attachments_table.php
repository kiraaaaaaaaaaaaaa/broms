<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files uploaded to a task (stored on Google Drive). Rows are removed with
 * their task; the uploader reference is nulled if the user is deleted.
 */
return new class extends Migration
{
    /**
     * Create the task_attachments table unless it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('task_attachments')) {
            return;
        }

        // NOTE: google_drive_file_id is added later (after file_path) by
        // 2026_11_05_024655_add_google_drive_file_id_to_task_attachments_table.
        // TaskAttachment sets $timestamps = false; created_at must default to
        // now because TaskController::resubmitForReview compares it with
        // task_reviews.returned_at.
        Schema::create('task_attachments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('task_id')
                ->constrained('tasks')
                ->cascadeOnDelete();

            $table->foreignId('uploaded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('original_name', 255);

            // Currently always the literal 'google-drive' for Drive uploads.
            $table->string('file_path', 500);

            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['task_id', 'created_at']);
        });
    }

    /**
     * Drop the task_attachments table.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_attachments');
    }
};
