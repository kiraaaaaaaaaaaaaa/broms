<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * last_seen_at on "Act as" visits: the last request made while acting
 * (updated about once a minute by Impersonation::touch()). A visit whose
 * browser was closed is never stopped by a request, so
 * Impersonation::closeStale() ends it at last_seen_at + IDLE_MINUTES
 * instead of leaving it "Still acting".
 */
return new class extends Migration
{
    /**
     * Add last_seen_at after started_at plus an (ended_at, last_seen_at) index
     * for closeStale()'s open-visit lookup; skipped when the column exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('impersonation_logs') || Schema::hasColumn('impersonation_logs', 'last_seen_at')) {
            return;
        }

        Schema::table('impersonation_logs', function (Blueprint $table) {
            $table->dateTime('last_seen_at')->nullable()->after('started_at');
            $table->index(['ended_at', 'last_seen_at']);
        });
    }

    /**
     * Drop the index and the column if present.
     */
    public function down(): void
    {
        if (! Schema::hasTable('impersonation_logs') || ! Schema::hasColumn('impersonation_logs', 'last_seen_at')) {
            return;
        }

        Schema::table('impersonation_logs', function (Blueprint $table) {
            $table->dropIndex(['ended_at', 'last_seen_at']);
            $table->dropColumn('last_seen_at');
        });
    }
};
