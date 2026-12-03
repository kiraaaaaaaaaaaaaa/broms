<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables for the database cache store (CACHE_STORE=database): cache holds
 * cached values, cache_locks holds atomic locks.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Each table is created only when it does not exist yet.
     */
    public function up(): void
    {
        if (! Schema::hasTable('cache')) Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        if (! Schema::hasTable('cache_locks')) Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
    }

    /**
     * Reverse the migrations.
     *
     * Drops both cache tables.
     */
    public function down(): void
    {
        Schema::dropIfExists('cache');
        Schema::dropIfExists('cache_locks');
    }
};
