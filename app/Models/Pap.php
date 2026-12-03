<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A PAP (Program / Activity / Project), the planning unit BROMS monitors
 * (table paps, soft-deleted). A PAP belongs to a fiscal year and a division,
 * is classified by program, output category and fund source, and has a focal
 * person, a lifecycle status (PapStatus), activities, tasks and a budget
 * ledger (allocations and transactions).
 *
 * Managed in PAP Management (PapController). Who may see or manage a PAP is
 * decided by App\Services\PapScope (division / sector / section / own), not by
 * this model. google_drive_folder_id is the PAP's folder in the central
 * Google Drive (App\Services\GoogleDriveService).
 */
class Pap extends Model
{
    use SoftDeletes;

    protected $table = 'paps';

    protected $fillable = [
        'fiscal_year_id',
        'division_id',
        'fund_source_id',
        'google_drive_folder_id',
        'program_id',
        'output_category_id',
        'focal_user_id',
        'pap_code',
        'name',
        'description',
        'status_id',
        'start_date',
        'end_date',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    /** Fiscal year the PAP is planned under. */
    public function fiscalYear()
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /** Owning division; drives the division / sector scope rules in PapScope. */
    public function division()
    {
        return $this->belongsTo(Division::class);
    }

    /** Fund source the PAP is charged to. */
    public function fundSource()
    {
        return $this->belongsTo(FundSource::class);
    }

    /** Program the PAP falls under. */
    public function program()
    {
        return $this->belongsTo(Program::class);
    }

    /** Output category (within the program). */
    public function outputCategory()
    {
        return $this->belongsTo(OutputCategory::class);
    }

    /** Focal person responsible for the PAP. */
    public function focalUser()
    {
        return $this->belongsTo(User::class, 'focal_user_id');
    }

    /** Lifecycle status (Draft, Approved, Ongoing, ...). */
    public function status()
    {
        return $this->belongsTo(PapStatus::class, 'status_id');
    }

    /**
     * Rows of pap_assignments (PapAssignment stub model). Not used by
     * PapScope, which decides visibility from the PAP's tasks instead.
     */
    public function assignments()
    {
        return $this->hasMany(PapAssignment::class);
    }

    /** Activities planned under this PAP. */
    public function activities()
    {
        return $this->hasMany(PapActivity::class);
    }

    /** Planned task lines (pap_activity_tasks; PapActivityTask stub model). */
    public function activityTasks()
    {
        return $this->hasMany(PapActivityTask::class);
    }

    /** Tasks done for this PAP (KIND_PAP tasks). */
    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    /** Budget lines allocated to this PAP. */
    public function budgetAllocations()
    {
        return $this->hasMany(BudgetAllocation::class);
    }

    /** Budget ledger entries (obligations, disbursements) recorded against this PAP. */
    public function budgetTransactions()
    {
        return $this->hasMany(BudgetTransaction::class);
    }

    /**
     * PAP code for display; falls back to the record id so a row is never
     * blank in a report.
     */
    public function controlNumber(): string
    {
        return $this->pap_code ?: 'PAP-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }
}
