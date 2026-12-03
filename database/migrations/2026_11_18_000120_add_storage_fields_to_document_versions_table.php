<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where each version's file lives: "drive" (file_path = Google Drive file
 * ID) or "local" (file_path = path on the private 'local' disk, under
 * storage/app/private/documents). Existing rows were Drive uploads.
 */
return new class extends Migration
{
    /**
     * Add storage (default "drive", which also labels existing rows) and
     * mime_type, each only if missing.
     */
    public function up(): void
    {
        Schema::table('document_versions', function (Blueprint $table) {
            if (! Schema::hasColumn('document_versions', 'storage')) {
                $table->string('storage', 10)->default('drive');
            }
            if (! Schema::hasColumn('document_versions', 'mime_type')) {
                $table->string('mime_type', 150)->nullable();
            }
        });
    }

    /**
     * Drop both columns if present.
     */
    public function down(): void
    {
        Schema::table('document_versions', function (Blueprint $table) {
            foreach (['storage', 'mime_type'] as $column) {
                if (Schema::hasColumn('document_versions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
