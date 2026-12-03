<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Task status lookup (table task_statuses): Pending, In Progress, For Review,
 * For Revision, Completed, On Hold, Cancelled (TaskStatusSeeder). Workflow
 * and report code compares statuses by name, so renaming a seeded status
 * changes behaviour. is_terminal marks Completed and Cancelled in the seed.
 */
class TaskStatus extends Model
{
    protected $table = 'task_statuses';

    public $timestamps = false;

    protected $fillable = [
        'name',
        'color',
        'description',
        'is_terminal',
        'sort_order',
        'is_active',
    ];

    protected $casts = [
        'is_terminal' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /** Tasks currently in this status. */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'status_id');
    }
}