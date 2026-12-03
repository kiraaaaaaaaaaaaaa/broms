<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A private to-do or sticky note owned by one user ("My Work").
 * Not part of the official task record.
 *
 * Table personal_todos (soft-deleted). Created, edited, reordered and ticked
 * on the My Work board by MyWorkController; PersonalTodoPolicy keeps every
 * item owner-only, administrators included. A card may point at a task or
 * document the owner can open (task_id / document_id). Open to-dos due today
 * get a PersonalTodoReminder from the SendUpcomingReminders command.
 */
class PersonalTodo extends Model
{
    use SoftDeletes;

    /** 'todo' is a checkable item; 'note' is a sticky note. */
    public const TYPES = ['todo', 'note'];

    /** Board columns a personal card can sit in. 'open' is the Pending column. */
    public const STATUSES = ['open', 'in_progress', 'for_review', 'for_revision', 'done'];

    /** Muted paper tints for notes (mapped to CSS tokens in my-work.css). */
    public const COLORS = ['manila', 'sage', 'sky', 'rose'];

    public const COLOR_LABELS = [
        'manila' => 'Manila',
        'sage' => 'Sage',
        'sky' => 'Sky',
        'rose' => 'Rose',
    ];

    protected $table = 'personal_todos';

    protected $fillable = [
        'user_id',
        'type',
        'body',
        'due_date',
        'status',
        'color',
        'pinned',
        'position',
        'task_id',
        'document_id',
        'done_at',
    ];

    protected $casts = [
        'due_date' => 'date',
        'pinned' => 'boolean',
        'position' => 'integer',
        'done_at' => 'datetime',
    ];

    protected $attributes = [
        'type' => 'todo',
        'status' => 'open',
        'pinned' => false,
        'position' => 0,
    ];

    /** Owner of the item; the only person who may see or change it. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Optional task the card refers to. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** Optional document the card refers to. */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** Items owned by the given user. */
    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /** To-do items only (not notes). */
    public function scopeTodos(Builder $query): Builder
    {
        return $query->where('type', 'todo');
    }

    /** Sticky notes only. */
    public function scopeNotes(Builder $query): Builder
    {
        return $query->where('type', 'note');
    }

    /** Items in any column except Done. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', '!=', 'done');
    }

    /** True when the item sits in the Done column. */
    public function isDone(): bool
    {
        return $this->status === 'done';
    }

    /** True for a sticky note rather than a to-do. */
    public function isNote(): bool
    {
        return $this->type === 'note';
    }
}
