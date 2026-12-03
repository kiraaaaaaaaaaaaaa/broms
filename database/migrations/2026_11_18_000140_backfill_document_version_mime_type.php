<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Version rows written before 2026_11_18_000120 have mime_type NULL, which
 * hid "View" links and made documents.preview answer 415. Fill them from
 * the file extension, then from the parent document's mime_type.
 * Data-only: down() is a no-op (the column itself belongs to 000120).
 */
return new class extends Migration
{
    /**
     * Walk versions with no mime_type and set it from the extension (pdf, jpg,
     * jpeg, png) or else the parent document's mime_type; rows with neither
     * stay null.
     */
    public function up(): void
    {
        DB::table('document_versions')
            ->whereNull('mime_type')
            ->orderBy('id')
            ->select(['id', 'document_id', 'original_name'])
            ->each(function ($version) {
                $mime = match (strtolower(pathinfo((string) $version->original_name, PATHINFO_EXTENSION))) {
                    'pdf' => 'application/pdf',
                    'jpg', 'jpeg' => 'image/jpeg',
                    'png' => 'image/png',
                    default => DB::table('documents')->where('id', $version->document_id)->value('mime_type'),
                };

                if ($mime) {
                    DB::table('document_versions')->where('id', $version->id)->update(['mime_type' => $mime]);
                }
            });
    }

    /**
     * No-op: data-only migration.
     */
    public function down(): void
    {
        //
    }
};
