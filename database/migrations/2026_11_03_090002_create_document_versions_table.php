<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * File version history of a document; version_no is unique per document.
 * The storage and mime_type columns are added by 2026_11_18_000120.
 */
return new class extends Migration
{
    /**
     * Create the document_versions table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('document_versions')) {
            Schema::create('document_versions', function (Blueprint $table) {
                $table->id();

                $table->foreignId('document_id')
                    ->constrained('documents')
                    ->cascadeOnDelete();

                $table->unsignedInteger('version_no')->default(1);

                // Google Drive file ID (or a storage path) of this version.
                $table->string('file_path', 500);
                $table->string('original_name', 255)->nullable();
                $table->unsignedBigInteger('file_size')->nullable();
                $table->text('change_notes')->nullable();

                $table->foreignId('uploaded_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                // Model sets $timestamps = false and fills created_at manually.
                $table->timestamp('created_at')->nullable()->useCurrent();

                $table->unique(['document_id', 'version_no']);
            });
        }
    }

    /**
     * Drop the document_versions table.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_versions');
    }
};
