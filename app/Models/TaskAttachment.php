<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;


/**
 * A file uploaded to a task (table task_attachments). TaskController uploads
 * the file to Google Drive (GoogleDriveService, under the PAP / activity or
 * General Tasks folder) and records it here: google_drive_file_id is the
 * Drive file and file_path is the marker "google-drive". Resubmitting
 * returned work requires an attachment created after the latest return.
 * created_at is filled by the database (no Eloquent timestamps).
 */
class TaskAttachment extends Model
{
    protected $table = 'task_attachments';

    public $timestamps = false;

    protected $fillable = [
        'task_id',
        'uploaded_by',
        'original_name',
        'file_path',
        'mime_type',
        'file_size',
        'google_drive_file_id',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'created_at' => 'datetime',
    ];

    /** The task the file belongs to. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    /** User who uploaded the file. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

}