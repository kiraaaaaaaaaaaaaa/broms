<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Categories that documents can be filed under (documents.category_id).
 */
return new class extends Migration
{
    /**
     * Create the document_categories table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('document_categories')) {
            Schema::create('document_categories', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150)->unique();
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true)->index();

                // Model sets $timestamps = false; columns are kept for auditing
                // and filled by the database defaults.
                $table->timestamp('created_at')->nullable()->useCurrent();
                $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
            });
        }
    }

    /**
     * Drop the document_categories table.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_categories');
    }
};
