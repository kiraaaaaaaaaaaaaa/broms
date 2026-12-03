<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit trail of a registered document (document_access_logs): who opened
 * the record, viewed or downloaded the file, printed the routing slip,
 * edited the details or deleted it, and from which IP address.
 *
 * Rows are written by DocumentController (a repeat "view" or "slip" by the
 * same person within a short window is skipped there) and are never
 * edited; the document page and the dashboard's recent activity read them. "update" and "delete" rows
 * carry field => {old, new} pairs in changes. No updated_at.
 */
class DocumentAccessLog extends Model
{
    // acting_by while an administrator acts as the user ("Act as").
    use Concerns\RecordsActingBy;

    protected $table = 'document_access_logs';

    public $timestamps = false;

    protected $fillable = [
        'document_id',
        'user_id',
        'action',
        'changes',
        'ip_address',
        'created_at',
    ];

    /** Plain labels for the fields an "update" row can carry. */
    public const FIELD_LABELS = [
        'subject' => 'Subject',
        'category_id' => 'Category',
        'document_number' => 'Reference no.',
        'sender' => 'From',
        'recipient' => 'To',
        'document_date' => 'Date of document',
        'date_received' => 'Date received',
        'description' => 'Remarks',
    ];

    /** action values => plain labels for the history list. */
    public const ACTION_LABELS = [
        'view' => 'Opened record',
        'preview' => 'Viewed file',
        'download' => 'Downloaded file',
        'slip' => 'Printed slip',
        'update' => 'Edited details',
        'delete' => 'Deleted',
    ];

    /** changes is stored as JSON (field => {old, new}, set on update and delete rows); created_at is a datetime. */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** Plain label for the action; unknown actions are just capitalised. */
    public function actionLabel(): string
    {
        return self::ACTION_LABELS[$this->action] ?? ucfirst((string) $this->action);
    }

    /** The document this row is about. */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    /** The account the action was done as (see actorName() for acting). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}