<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One status change of an external task routing (table task_routing_logs):
 * action ("Document Dispatched", "Routing Status Updated", "Liaison Routing
 * Status Updated", ...), previous and new status, remarks and structured
 * details. Written by TaskController; shown on the task page and the liaison
 * QR page. Append-only, so only created_at is kept.
 */
class TaskRoutingLog extends Model
{
    // acting_by while an administrator acts as the user ("Act as").
    use Concerns\RecordsActingBy;

    protected $table = 'task_routing_logs';

    public $timestamps = false;

    protected $fillable = [
        'task_routing_id',
        'user_id',
        'action',
        'previous_status',
        'new_status',
        'remarks',
        'details',
        'created_at',
    ];

    protected $casts = [
        'details' => 'array',
        'created_at' => 'datetime',
    ];

    /** The routing this entry belongs to. */
    public function routing(): BelongsTo
    {
        return $this->belongsTo(TaskRouting::class, 'task_routing_id');
    }

    /** User who made the change; null for liaison updates from the QR page. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

}