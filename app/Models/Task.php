<?php

namespace App\Models;

use App\Services\IdGenerator;
use App\Services\WorkflowProgressService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A task: the unit of work in BROMS (table tasks, soft-deleted). Filed under
 * a PAP (optionally one of its activities) or as a General task with no PAP
 * (see KIND_*). Each task has a primary assignee plus co-assignees, a status
 * (TaskStatus), an optional task type, and a review workflow copied from a
 * WorkflowTemplate on create: internal reviewer groups (TaskReview) and
 * external routings to divisions / offices (TaskRouting) that share one
 * review_order sequence.
 *
 * Managed by TaskController. Who may open a task and how far along it is are
 * decided by App\Services\WorkflowProgressService (and PapScope), not here.
 * qr_review_token opens the liaison QR page for the task's external routings.
 * task_code holds the printed control number (assignCode()).
 */
class Task extends Model
{
    use SoftDeletes;

    /** Office or admin work, not linked to a PAP or activity (pap_id null). */
    public const KIND_GENERAL = 'general';

    /** Work for a PAP (and optionally one of its activities). */
    public const KIND_PAP = 'pap';

    /** Allowed values of tasks.kind. */
    public const KINDS = [self::KIND_GENERAL, self::KIND_PAP];

    protected $table = 'tasks';

    protected $fillable = [
        'pap_id',
        'pap_activity_id',
        'pap_activity_task_id',
        'title',
        'description',
        'assigned_to',
        'created_by',
        'status_id',
        'priority',
        'start_date',
        'due_date',
        'completed_at',
        'external_link',
        'qr_review_token',
        'workflow_template_id',
        'task_type_id',
        'kind',
        'task_name',
    ];

    protected $casts = [
        'start_date' => 'date',
        'due_date' => 'date',
        'completed_at' => 'datetime',
    ];

    /** Review workflow template the task's reviews and routings were built from. */
    public function workflowTemplate()
    {
        return $this->belongsTo(WorkflowTemplate::class, 'workflow_template_id');
    }

    /** Parent PAP; null for a General task. */
    public function pap(): BelongsTo
    {
        return $this->belongsTo(Pap::class, 'pap_id');
    }

    /** Parent PAP activity, when the task carries out one. */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(PapActivity::class, 'pap_activity_id');
    }

    /** Planned task line this task comes from (PapActivityTask stub; usually null). */
    public function activityTask(): BelongsTo
    {
        return $this->belongsTo(PapActivityTask::class, 'pap_activity_task_id');
    }

    /** Primary assignee (tasks.assigned_to). */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** User who created the task. */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Current task status. */
    public function status(): BelongsTo
    {
        return $this->belongsTo(TaskStatus::class, 'status_id');
    }

    /** Assignment rows: the primary assignee and any co-assignees. */
    public function assignments(): HasMany
    {
        return $this->hasMany(TaskAssignment::class, 'task_id');
    }

    /** Internal reviewer steps, in workflow group order (review_order). */
    public function reviews(): HasMany
    {
        return $this->hasMany(TaskReview::class, 'task_id')
            ->orderBy('review_order');
    }

    /**
     * Versioned task documents (task_documents). No screen writes these;
     * TaskController only removes them, with their Drive files, when a task
     * is permanently deleted.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(TaskDocument::class, 'task_id');
    }

    /** Comments on the task. */
    public function comments(): HasMany
    {
        return $this->hasMany(TaskComment::class, 'task_id');
    }

    /** Files uploaded to the task (stored on Google Drive). */
    public function attachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class, 'task_id');
    }

    /** Task history entries (Created, Submitted for Review, Reassigned, ...). */
    public function activityLogs(): HasMany
    {
        return $this->hasMany(TaskActivityLog::class, 'task_id');
    }

    /** External routings to divisions / offices, in workflow group order. */
    public function routings(): HasMany
    {
        return $this->hasMany(TaskRouting::class, 'task_id')
            ->orderBy('review_order');
    }

    /**
     * A General task has no PAP (tasks.kind = general, pap_id null). Rows
     * without a PAP are treated as General even if kind was not set.
     */
    public function isGeneral(): bool
    {
        return $this->getAttribute('kind') === self::KIND_GENERAL
            || $this->getAttribute('pap_id') === null;
    }

    /** Task type picked on create; it suggests the review workflow. */
    public function taskType(): BelongsTo
    {
        return $this->belongsTo(TaskType::class, 'task_type_id');
    }

    /**
     * Workflow progress, 0-100. One definition for every screen: see
     * WorkflowProgressService::progressDetail(). Eager-load
     * WorkflowProgressService::PROGRESS_RELATIONS on lists.
     */
    public function getProgressAttribute(): float
    {
        return (float) app(WorkflowProgressService::class)->progress($this);
    }

    /**
     * The printed task control number (TSK-2026-0012). Uses the stored
     * task_code (set on create from Settings > Numbering, see assignCode());
     * a row without one shows the number BROMS always printed for it.
     */
    public function controlNumber(): string
    {
        $stored = array_key_exists('task_code', $this->attributes)
            ? $this->attributes['task_code']
            : null;

        return $stored ?: $this->legacyControlNumber();
    }

    /** TSK-{year created}-{id}: the number before task_code was stored. */
    public function legacyControlNumber(): string
    {
        return sprintf(
            'TSK-%d-%04d',
            $this->created_at?->year ?? now()->year,
            $this->id
        );
    }

    /**
     * Give a new task its control number (IdGenerator, entity "task"). Call
     * right after the task is created, inside the same transaction. Rows
     * saved without a number (seeders, imports) get their printed number
     * stored first, so the counter never hands it out again.
     */
    public function assignCode(): string
    {
        if (filled($this->getAttribute('task_code'))) {
            return $this->task_code;
        }

        static::storeLegacyCodes($this->id);

        $code = IdGenerator::next(IdGenerator::TASK, [
            'date' => $this->created_at ?? now(),
            'division' => $this->pap?->division_id ?? $this->creator?->division_id,
        ]);

        $this->forceFill(['task_code' => $code])->saveQuietly();

        return $code;
    }

    /** Store the printed number on every other task that has none yet. */
    public static function storeLegacyCodes(?int $exceptId = null): void
    {
        static::withTrashed()
            ->whereNull('task_code')
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->orderBy('id')
            ->chunkById(500, function ($tasks) {
                foreach ($tasks as $task) {
                    $code = $task->legacyControlNumber();

                    // Already issued to another task: leave this row as it is.
                    if (static::withTrashed()->where('task_code', $code)->exists()) {
                        continue;
                    }

                    // Query update: the task's "last updated" time stays as it was.
                    static::withTrashed()->whereKey($task->id)->toBase()->update(['task_code' => $code]);
                }
            });
    }

    /**
     * Ids of tasks whose control number is this code: the stored number in
     * any configured format (leading zeros optional, any letter case), or
     * the printed number of a row without a stored one. Not scoped: callers
     * add the code to a query that is already limited to what the user may
     * open.
     *
     * @return array<int, int>
     */
    public static function idsMatchingCode(string $term): array
    {
        $term = strtoupper(trim($term));

        // Blank, very long or multi-word input cannot be a control number.
        if ($term === '' || strlen($term) > 60 || preg_match('/\s/', $term)) {
            return [];
        }

        $matches = IdGenerator::matches($term, [IdGenerator::TASK]);
        $codes = array_values(array_unique([$term, ...array_column($matches, 'code')]));

        $ids = static::withTrashed()->whereIn('task_code', $codes)->pluck('id')->map(fn ($id) => (int) $id)->all();

        // A legacy number embeds the task id as its sequence, so a row
        // without task_code can be found by id and its printed number compared.
        foreach ($matches as $match) {
            $legacy = static::withTrashed()->whereNull('task_code')->find($match['seq']);

            if ($legacy && in_array(strtoupper($legacy->legacyControlNumber()), $codes, true)) {
                $ids[] = (int) $legacy->id;
            }
        }

        return array_values(array_unique($ids));
    }
}
