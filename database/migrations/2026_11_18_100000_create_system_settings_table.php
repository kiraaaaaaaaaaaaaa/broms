<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * System-wide settings as key/value rows (App\Models\SystemSetting), e.g.
 * app_mode (unconfigured|demo|production) and setup_completed_at.
 * Kept when the system switches to Production (SystemModeService).
 */
return new class extends Migration
{
    /**
     * Create the key/value table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('system_settings')) {
            return;
        }

        Schema::create('system_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('system_settings');
    }
};
