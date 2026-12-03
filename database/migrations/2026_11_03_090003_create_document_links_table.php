<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links a document to a related record (a task or a PAP), so it shows on that
 * record's page. Each (document, record) pair is stored once.
 */
return new class extends Migration
{
    /**
     * Create the document_links table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('document_links')) {
            Schema::create('document_links', function (Blueprint $table) {
                $table->id();

                $table->foreignId('document_id')
                    ->constrained('documents')
                    ->cascadeOnDelete();

                // Polymorphic-style link: related_type is a short key from
                // DocumentLink::TYPES ("task", "pap"); older rows may hold a
                // full class name.
                $table->string('related_type', 255);
                $table->unsignedBigInteger('related_id');

                // Model sets $timestamps = false and fills created_at manually.
                $table->timestamp('created_at')->nullable()->useCurrent();

                $table->index(['related_type', 'related_id']);
                $table->unique(['document_id', 'related_type', 'related_id'], 'document_links_document_related_unique');
            });
        }
    }

    /**
     * Drop the document_links table.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_links');
    }
};
