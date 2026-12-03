<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Document registry records (incoming, outgoing and digital documents).
 * Soft-deleted.
 */
return new class extends Migration
{
    /**
     * Core documents table.
     *
     * The registry fields (classification, document_code, document_number,
     * subject, document_date, date_received) are added later by
     * 2026_11_09_033609_add_document_registry_fields_to_documents_table,
     * so they are intentionally NOT created here.
     */
    public function up(): void
    {
        if (! Schema::hasTable('documents')) {
            Schema::create('documents', function (Blueprint $table) {
                $table->id();

                $table->foreignId('category_id')
                    ->nullable()
                    ->constrained('document_categories')
                    ->nullOnDelete();

                // DocumentController stores the subject (max 500) as the title.
                $table->string('title', 500);
                $table->text('description')->nullable();

                $table->string('original_name', 255)->nullable();

                // Holds the Google Drive file ID (or a storage path).
                $table->string('file_path', 500)->nullable(); // Google Drive file ID; nullable so registry entries can exist before upload.
                $table->string('mime_type', 150)->nullable();
                $table->unsignedBigInteger('file_size')->nullable();

                $table->foreignId('uploaded_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                // Legacy flag, no longer used for access: Document::scopeVisibleTo
                // decides access from the organization hierarchy. Old rows hold
                // System | Private | Division | Office; DocumentController::store
                // writes 'Restricted' on new documents.
                $table->string('visibility', 20)->default('System')->index();

                $table->timestamps();
                $table->softDeletes();

                $table->index('created_at');
            });
        }
    }

    /**
     * Drop the documents table.
     */
    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
