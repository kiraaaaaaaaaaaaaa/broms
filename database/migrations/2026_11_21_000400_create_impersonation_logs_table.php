<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Act as" visits (App\Services\Impersonation): one row each time an
 * administrator starts acting as another user, closed when they return to
 * their own account.
 *
 * end_reason: manual (Return to my account) | logout (Sign out while acting)
 * | idle (no activity for Impersonation::IDLE_MINUTES) | revoked (the
 * administrator or the person lost access, or the session no longer
 * matched).
 *
 * Both user columns are kept nullable (nullOnDelete): the history must
 * outlive a deleted account.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('impersonation_logs')) {
            return;
        }

        Schema::create('impersonation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('impersonator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('target_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();
            $table->timestamps();

            $table->index(['impersonator_id', 'started_at']);
            $table->index(['target_id', 'started_at']);
            $table->index('started_at');
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('impersonation_logs');
    }
};
