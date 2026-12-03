<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Colour theme chosen by the user (topbar user menu > Dark mode, or My
 * profile > Appearance). Null or "light" = light (the default), "dark" =
 * dark. Stored per account because office PCs are shared.
 */
return new class extends Migration
{
    /**
     * Add the nullable column; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasColumn('users', 'theme')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('theme', 10)->nullable();
        });
    }

    /**
     * Drop the column if present.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('users', 'theme')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('theme');
        });
    }
};
