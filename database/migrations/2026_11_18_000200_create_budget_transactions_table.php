<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Obligations and disbursements recorded against a budget allocation line.
 *
 * budget_allocations.allocated_amount is the allotment. Its obligated_amount
 * and expended_amount columns are kept as running totals of these rows
 * (BudgetAllocation::recalculateTotals), so older queries that read them
 * still agree with the ledger.
 */
return new class extends Migration
{
    /**
     * Create the table; skipped when it already exists.
     */
    public function up(): void
    {
        if (Schema::hasTable('budget_transactions')) {
            return;
        }

        Schema::create('budget_transactions', function (Blueprint $table) {
            $table->id();

            $table->foreignId('budget_allocation_id')->constrained('budget_allocations')->cascadeOnDelete();

            // Denormalised for report queries; always equals the allocation's pap_id.
            $table->unsignedBigInteger('pap_id')->nullable()->index();

            // Obligation (ORS/BURS) or Disbursement (DV / check).
            $table->string('type', 20);

            $table->date('transaction_date');
            $table->string('reference_no', 60)->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('particulars')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['type', 'transaction_date']);
        });
    }

    /**
     * Drop the table.
     */
    public function down(): void
    {
        Schema::dropIfExists('budget_transactions');
    }
};
