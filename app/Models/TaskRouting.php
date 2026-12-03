<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An external routing of a task to another division or office (table
 * task_routings), created by TaskController from the task's workflow
 * template alongside the internal reviews; review_order is the workflow
 * group number shared with TaskReview.
 *
 * destination_type is "division" or "office" and destination_id points into
 * that table, so use destinationDivision() or destinationOffice() to match.
 * Status starts Pending, becomes Dispatched when its group is forwarded, and
 * is then updated by staff or by a liaison on the task's QR page (Received,
 * Completed, Returned, For Revision, On Hold). The QR page records the
 * receiving person by typed name (receiving_*) and an optional photo on
 * Google Drive, leaving action_by null. Every change is logged in
 * TaskRoutingLog.
 */
class TaskRouting extends Model
{
    protected $table = 'task_routings';

    protected $fillable = [
        'task_id',
        'workflow_step_id',
        'destination_type',
        'destination_id',
        'review_order',
        'status',
        'qr_token',
        'dispatched_by',
        'dispatched_at',
        'receiving_name',
        'receiving_position',
        'receiving_office',
        'received_at',
        'receiving_photo_drive_id',
        'receiving_photo_name',
        'receiving_remarks',
        'remarks',
        'action_by',
        'action_at',
    ];

    protected $casts = [
        'destination_id' => 'integer',
        'review_order' => 'integer',
        'dispatched_at' => 'datetime',
        'received_at' => 'datetime',
        'action_at' => 'datetime',
    ];

    /** The routed task. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /** Workflow template step this routing was created from. */
    public function workflowStep(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'workflow_step_id');
    }

    /** User who dispatched the routing (forwarded its workflow group). */
    public function dispatcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    /** User behind the last status change; null for changes made on the QR page. */
    public function actionBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'action_by');
    }

    /** Status change history, oldest first. */
    public function logs(): HasMany
    {
        return $this->hasMany(TaskRoutingLog::class, 'task_routing_id')
            ->orderBy('created_at');
    }
    /** Destination division; only meaningful when destination_type is "division". */
    public function destinationDivision(): BelongsTo
    {
        return $this->belongsTo(Division::class, 'destination_id');
    }

    /** Destination office; only meaningful when destination_type is "office". */
    public function destinationOffice(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'destination_id');
    }

    public function destinationSection(): BelongsTo
    {
        return $this->belongsTo(OrganizationalUnit::class, 'destination_id');
    }
}
