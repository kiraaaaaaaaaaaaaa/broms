<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An obligation (ORS/BURS) or disbursement (DV / check) against a budget line.
 *
 * Table: budget_transactions, the ledger behind a BudgetAllocation's
 * obligated_amount / expended_amount (BudgetAllocation::recalculateTotals()).
 * pap_id is stored too, so Pap::budgetTransactions() reads a PAP's whole ledger
 * directly.
 * Added, edited and deleted from the PAP page (PapController), with every
 * change written to budget_audit_logs.
 */
class BudgetTransaction extends Model
{
    /** type values. */
    public const OBLIGATION = 'Obligation';

    public const DISBURSEMENT = 'Disbursement';

    public const TYPES = [self::OBLIGATION, self::DISBURSEMENT];

    protected $table = 'budget_transactions';

    protected $fillable = [
        'budget_allocation_id',
        'pap_id',
        'type',
        'transaction_date',
        'reference_no',
        'amount',
        'particulars',
        'created_by',
    ];

    protected $casts = [
        'transaction_date' => 'date',
        'amount' => 'decimal:2',
    ];

    /** The budget line this entry is charged to. */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(BudgetAllocation::class, 'budget_allocation_id');
    }

    /** The PAP the budget line belongs to. */
    public function pap(): BelongsTo
    {
        return $this->belongsTo(Pap::class);
    }

    /** Who recorded the entry. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
