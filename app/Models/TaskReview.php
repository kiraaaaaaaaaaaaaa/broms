<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One internal reviewer's step on a task (table task_reviews). Created by
 * TaskController from the task's workflow template, one row per reviewer per
 * workflow group; review_order is the group number shared with the task's
 * external routings (TaskRouting), and several reviewers can share a group.
 *
 * Status moves Pending -> Received -> Completed or Returned (also "Not
 * Applicable"). Only the assigned reviewer may update their own row, and only
 * after their group has been forwarded. WorkflowProgressService reads these
 * rows for progress and "waiting for my review" lists.
 */
class TaskReview extends Model
{
    protected $table = 'task_reviews';

    protected $fillable = [
        'task_id',
        'reviewer_id',
        'workflow_step_id',
        'review_order',
        'status',
        'remarks',
        'received_at',
        'reviewed_at',
        'returned_at',
    ];

    protected $casts = [
        'review_order' => 'integer',
        'received_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'returned_at' => 'datetime',
    ];

    /** The task under review. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /** The reviewer responsible for this step. */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    /** Workflow template step this review was created from. */
    public function workflowStep(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'workflow_step_id');
    }
}