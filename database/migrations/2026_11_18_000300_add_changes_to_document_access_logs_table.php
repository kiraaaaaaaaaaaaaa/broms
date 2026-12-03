<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Document detail edits and deletes are recorded in document_access_logs
 * (action "update" / "delete"). `changes` holds what changed:
 *   {"subject": {"old": "...", "new": "..."}, ...}
 * Plain view/preview/download/slip rows leave it null.
 */
return new class extends Migration
{
    /**
     * Add the nullable JSON column after action; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('document_access_logs', 'changes')) {
            return;
        }

        Schema::table('document_access_logs', function (Blueprint $table) {
            $table->json('changes')->nullable()->after('action');
        });
    }

    /**
     * Drop the column if present.
     */
    public function down(): void
    {
        if (Schema::hasColumn('document_access_logs', 'changes')) {
            Schema::table('document_access_logs', function (Blueprint $table) {
                $table->dropColumn('changes');
            });
        }
    }
};
