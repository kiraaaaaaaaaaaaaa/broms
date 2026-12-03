<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Legacy per-user Google Drive OAuth tokens (one row per user). Drive access
 * now uses the single shared account in google_drive_settings
 * (2026_11_04_054539), which copies the latest row from here.
 */
return new class extends Migration
{
    /**
     * Create the google_drive_connections table unless it already exists.
     */
    public function up(): void
    {
        if (! Schema::hasTable('google_drive_connections')) Schema::create('google_drive_connections', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->unique()
                ->constrained('users')
                ->cascadeOnDelete();

            $table->string('google_user_id')->nullable();
            $table->string('google_email')->nullable();

            $table->longText('access_token');
            $table->longText('refresh_token')->nullable();

            $table->timestamp('expires_at')->nullable();
            $table->text('scopes')->nullable();
            $table->timestamp('connected_at')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Drop the google_drive_connections table.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_drive_connections');
    }
};