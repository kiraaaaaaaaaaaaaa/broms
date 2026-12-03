<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One budget line of a PAP: an allotment from a fund source, optionally per
 * expense class (PS, MOOE, CO) and object code.
 *
 * allocated_amount = allotment. obligated_amount and expended_amount are
 * running totals of budget_transactions (Obligation / Disbursement) and are
 * refreshed by recalculateTotals(), which PapController calls after every
 * ledger entry is added, edited or deleted. PapController also uses the
 * balance helpers below to refuse an obligation above the unobligated
 * balance or a disbursement above the unpaid obligations.
 *
 * Table: budget_allocations. Belongs to a PAP, fiscal year, fund source and
 * optionally one PAP activity; has many budget_transactions.
 */
class BudgetAllocation extends Model
{
    /** Expense class codes => full names (budget_allocations.expense_class). */
    public const EXPENSE_CLASSES = [
        'PS' => 'Personnel Services',
        'MOOE' => 'Maintenance and Other Operating Expenses',
        'CO' => 'Capital Outlay',
    ];

    protected $table = 'budget_allocations';

    protected $fillable = [
        'fiscal_year_id',
        'fund_source_id',
        'pap_id',
        'pap_activity_id',
        'expense_class',
        'object_code',
        'particulars',
        'allocated_amount',
        'obligated_amount',
        'expended_amount',
        'remarks',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'allocated_amount' => 'decimal:2',
        'obligated_amount' => 'decimal:2',
        'expended_amount' => 'decimal:2',
    ];

    /** The PAP this budget line belongs to. */
    public function pap(): BelongsTo
    {
        return $this->belongsTo(Pap::class);
    }

    /** Fiscal year of the allotment. */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /** Fund source the allotment comes from. */
    public function fundSource(): BelongsTo
    {
        return $this->belongsTo(FundSource::class);
    }

    /** The PAP activity this line is earmarked for, if any. */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(PapActivity::class, 'pap_activity_id');
    }

    /** Obligations and disbursements recorded against this line. */
    public function transactions(): HasMany
    {
        return $this->hasMany(BudgetTransaction::class);
    }

    /**
     * Refresh obligated_amount / expended_amount from the ledger (sums of
     * budget_transactions by type) and save them.
     */
    public function recalculateTotals(): static
    {
        $totals = $this->transactions()
            ->selectRaw('type, SUM(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $this->forceFill([
            'obligated_amount' => round((float) ($totals[BudgetTransaction::OBLIGATION] ?? 0), 2),
            'expended_amount' => round((float) ($totals[BudgetTransaction::DISBURSEMENT] ?? 0), 2),
        ])->save();

        return $this;
    }

    /** Allotment as a float, for arithmetic. */
    public function allotment(): float
    {
        return (float) $this->allocated_amount;
    }

    /** Stored total of obligations as a float. */
    public function obligations(): float
    {
        return (float) $this->obligated_amount;
    }

    /** Stored total of disbursements as a float. */
    public function disbursements(): float
    {
        return (float) $this->expended_amount;
    }

    /** Allotment not yet obligated. */
    public function unobligatedBalance(): float
    {
        return round($this->allotment() - $this->obligations(), 2);
    }

    /** Obligated but not yet paid out. */
    public function unpaidObligations(): float
    {
        return round($this->obligations() - $this->disbursements(), 2);
    }

    /**
     * "MOOE · 5-02-02-010 · Training expenses" style label, used in flash
     * messages and the budget change log; "Budget line #id" when none of
     * those fields are set.
     */
    public function label(): string
    {
        return collect([$this->expense_class, $this->object_code, $this->particulars])
            ->filter()
            ->implode(' · ') ?: 'Budget line #' . $this->id;
    }
}
