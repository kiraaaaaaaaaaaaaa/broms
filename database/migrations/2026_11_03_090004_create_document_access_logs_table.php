<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit log of who opened, previewed, downloaded, printed the slip of, edited
 * or deleted a document. The changes column is added by 2026_11_18_000300.
 */
return new class extends Migration
{
    /**
     * Create the document_access_logs table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('document_access_logs')) {
            Schema::create('document_access_logs', function (Blueprint $table) {
                $table->id();

                $table->foreignId('document_id')
                    ->constrained('documents')
                    ->cascadeOnDelete();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                // view, preview, download, slip, update or delete
                // (see DocumentAccessLog::ACTION_LABELS).
                $table->string('action', 50);
                $table->string('ip_address', 45)->nullable();

                // Model sets $timestamps = false and fills created_at manually.
                $table->timestamp('created_at')->nullable()->useCurrent();

                $table->index(['document_id', 'created_at']);
            });
        }
    }

    /**
     * Drop the document_access_logs table.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_access_logs');
    }
};
