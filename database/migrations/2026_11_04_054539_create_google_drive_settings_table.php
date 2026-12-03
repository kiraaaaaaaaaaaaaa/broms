<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Central Google Drive account used by the whole app (a single row, id 1,
 * connected by an administrator). Replaces the per-user
 * google_drive_connections table; the most recent connection is copied over
 * when this table is created.
 */
return new class extends Migration
{
    /**
     * Create the table, then copy the most recent per-user connection into it.
     * Skipped entirely when the table already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('google_drive_settings')) {
            return;
        }

        Schema::create('google_drive_settings', function (Blueprint $table) {
            $table->id();

            // The BROMS administrator who connected the account
            $table->foreignId('connected_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('google_user_id')->nullable();
            $table->string('google_email')->nullable();

            // Encrypted token values copied from the existing connection
            $table->longText('access_token')->nullable();
            $table->longText('refresh_token')->nullable();

            $table->timestamp('expires_at')->nullable();
            $table->text('scopes')->nullable();

            $table->string('root_folder_id')->nullable();
            $table->timestamp('connected_at')->nullable();

            $table->timestamps();
        });

        // Preserve an existing connection: copy the most recently
        // connected account into the central settings. Tokens are copied as
        // stored; both models use the same encrypted casts, so they still
        // decrypt with the same APP_KEY.
        if (Schema::hasTable('google_drive_connections')) {
            $connection = DB::table('google_drive_connections')
                ->orderByDesc('connected_at')
                ->first();

            if ($connection) {
                DB::table('google_drive_settings')->insert([
                    'id' => 1,
                    'connected_by' => $connection->user_id,
                    'google_user_id' => $connection->google_user_id,
                    'google_email' => $connection->google_email,
                    'access_token' => $connection->access_token,
                    'refresh_token' => $connection->refresh_token,
                    'expires_at' => $connection->expires_at,
                    'scopes' => $connection->scopes,
                    'root_folder_id' => $connection->root_folder_id ?? null,
                    'connected_at' => $connection->connected_at,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Drop the table. google_drive_connections is not touched, so running this
     * migration again re-copies the latest per-user connection; otherwise the
     * shared Drive account must be connected again.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_drive_settings');
    }
};
