<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

/**
 * Eloquent model over Laravel's standard database-notifications table
 * (notifications, UUID primary key, JSON `data`).
 *
 * In-app notifications (task assigned, document routed, reminders, ...) are
 * written and read through the Notifiable trait on User, which uses
 * Illuminate\Notifications\DatabaseNotification; application code does not
 * reference this model directly.
 */
class Notification extends Model
{
    use HasUuids;

    protected $table = 'notifications';

    protected $fillable = [
        'id',
        'type',
        'data',
        'notifiable_id',
        'notifiable_type',
        'read_at',
    ];

    /**
     * Attribute casts: `data` is the notification payload; read_at is null
     * while unread.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }
}
