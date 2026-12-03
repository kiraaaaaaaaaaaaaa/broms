<?php

namespace App\Models;

use App\Models\Concerns\RecordsActingBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment on a task (table task_comments), posted from the task page
 * through TaskController and listed in the task's discussion.
 */
class TaskComment extends Model
{
    // acting_by: the administrator who wrote it while acting as user_id.
    use RecordsActingBy;

    protected $table = 'task_comments';

    protected $fillable = [
        'task_id',
        'user_id',
        'comment',
    ];

    /** The task commented on. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /** Author of the comment (the account it was written as). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
