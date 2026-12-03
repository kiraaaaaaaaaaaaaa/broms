<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Superseded: the application uses `workflow_steps`, which
 * 2026_11_03_070030 now creates directly. Kept as a no-op so
 * databases that already recorded this migration stay consistent.
 */
return new class extends Migration
{
    /**
     * No-op; the rename is no longer performed.
     */
    public function up(): void
    {
        // Intentionally empty (see the class comment).
    }

    /**
     * No-op; there is nothing to reverse.
     */
    public function down(): void
    {
        // Intentionally empty (see the class comment).
    }
};
