<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit trail for budget lines (budget_allocations) and ledger entries
 * (budget_transactions): who changed what, when, old -> new.
 *
 * record_id / pap_id carry no foreign key on purpose: the trail must
 * outlive a deleted budget line or entry, which is exactly when it matters.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('budget_audit_logs')) {
            return;
        }

        Schema::create('budget_audit_logs', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('pap_id')->nullable();

            // "allocation" (budget line) or "transaction" (ORS/BURS or DV entry).
            $table->string('record_type', 20);
            $table->unsignedBigInteger('record_id');

            // created | updated | deleted
            $table->string('action', 20);

            // What the row was, for reading the log after it is gone,
            // e.g. "Obligation ORS-2026-11-0123" or "MOOE · 5-02-02-010 · Training expenses".
            $table->string('label')->nullable();

            // {"field": {"old": ..., "new": ...}} for updates; the full row for creates/deletes.
            $table->json('changes')->nullable();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable()->useCurrent();

            $table->index(['pap_id', 'created_at']);
            $table->index(['record_type', 'record_id']);
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('budget_audit_logs');
    }
};
