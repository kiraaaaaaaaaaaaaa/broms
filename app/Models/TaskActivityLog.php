<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in a task's history (table task_activity_logs): who did what
 * ("Created", "Submitted for Review", "Reassigned", ...) with structured
 * `details`. Written by TaskController on every task action and shown on the
 * task page's history timeline. created_at is filled by the database
 * (no Eloquent timestamps).
 */
class TaskActivityLog extends Model
{
    // acting_by while an administrator acts as the user ("Act as").
    use Concerns\RecordsActingBy;

    protected $table = 'task_activity_logs';

    public $timestamps = false;

    protected $fillable = [
        'task_id',
        'user_id',
        'action',
        'details',
    ];

    protected $casts = [
        'details' => 'array',
        'created_at' => 'datetime',
    ];

    /** The task this entry belongs to. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /** The user the action was done as (see acting_by for the real administrator). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}