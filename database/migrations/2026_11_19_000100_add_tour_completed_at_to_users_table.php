<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the user finished (or skipped) the quick tour. Null = the tour starts
 * by itself on their next visit to the dashboard / My Work. Stored per
 * account because office PCs are shared.
 */
return new class extends Migration
{
    /**
     * Add the nullable timestamp; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('users', 'tour_completed_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('tour_completed_at')->nullable();
        });
    }

    /**
     * Drop the column if present.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('users', 'tour_completed_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('tour_completed_at');
        });
    }
};
