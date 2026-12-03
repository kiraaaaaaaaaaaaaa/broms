<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person assigned to a task (table task_assignments, unique per task and
 * user). assignment_role is "Primary" for the main assignee (mirrored in
 * tasks.assigned_to) or "Assignee" for a co-assignee. Written by
 * TaskController on create, edit and reassignment; read by
 * WorkflowProgressService and PapScope to decide who may open a task.
 * assigned_at defaults to the insert time in the database.
 */
class TaskAssignment extends Model
{
    protected $table = 'task_assignments';

    public $timestamps = false;

    protected $fillable = [
        'task_id',
        'user_id',
        'assignment_role',
        'assigned_by',
    ];

    /** The assigned task. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /** The assigned user. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** User who made the assignment. */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
    protected $casts = [
    'assigned_at' => 'datetime',
];
}