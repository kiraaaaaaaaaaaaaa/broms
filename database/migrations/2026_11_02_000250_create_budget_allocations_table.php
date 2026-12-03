<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Budget lines of a PAP: allotments from a fund source, optionally per expense
 * class and object code. Managed from the PAP page (PapController) and read by
 * ReportService and DashboardMetrics.
 */
return new class extends Migration
{
    /**
     * Budget allocations per PAP / fund source (App\Models\BudgetAllocation;
     * FundSource::budgetAllocations() hasMany via fund_source_id).
     * allocated_amount is the allotment; obligated_amount and expended_amount
     * are running totals of budget_transactions (created by 2026_11_18_000200),
     * refreshed by BudgetAllocation::recalculateTotals(). Balances are derived
     * from these columns, not stored.
     */
    public function up(): void
    {
        if (Schema::hasTable('budget_allocations')) {
            return;
        }

        Schema::create('budget_allocations', function (Blueprint $table) {
            $table->id();

            $table->foreignId('fiscal_year_id')->nullable()->constrained('fiscal_years')->nullOnDelete();
            $table->foreignId('fund_source_id')->constrained('fund_sources')->restrictOnDelete();
            $table->foreignId('pap_id')->nullable()->constrained('paps')->cascadeOnDelete();
            $table->foreignId('pap_activity_id')->nullable()->constrained('pap_activities')->nullOnDelete();

            // Expense class: PS, MOOE or CO (validated against
            // BudgetAllocation::EXPENSE_CLASSES in PapController).
            $table->string('expense_class', 20)->nullable();
            $table->string('object_code', 50)->nullable();
            $table->string('particulars')->nullable();

            $table->decimal('allocated_amount', 15, 2)->default(0);
            $table->decimal('obligated_amount', 15, 2)->default(0);
            $table->decimal('expended_amount', 15, 2)->default(0);

            $table->text('remarks')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index('expense_class');
        });
    }

    /**
     * Drop the budget_allocations table.
     */
    public function down(): void
    {
        Schema::dropIfExists('budget_allocations');
    }
};
