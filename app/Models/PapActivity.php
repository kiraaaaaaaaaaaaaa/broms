<?php

namespace App\Models;


use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An activity planned under a PAP (table pap_activities, soft-deleted): a
 * dated piece of work with a focal person, a recorded status and the tasks
 * that carry it out.
 *
 * Listed and managed through ActivityController and shown on the calendar,
 * dashboard and Activity Monitoring report. Access follows the parent PAP
 * (scopeVisibleTo here, PapActivityPolicy for changes). Progress and the
 * report status are derived from the activity's tasks, not stored.
 * google_drive_folder_id is the activity's folder under the PAP in Google
 * Drive.
 */
class PapActivity extends Model
{
    use SoftDeletes;

    protected $table = 'pap_activities';

    protected $fillable = [
        'pap_id',
        'title',
        'description',
        'location',
        'start_date',
        'end_date',
        'quarter',
        'status',
        'focal_user_id',
        'created_by',
        'updated_by',
        'google_drive_folder_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    /** Parent PAP. */
    public function pap(): BelongsTo
    {
        return $this->belongsTo(Pap::class, 'pap_id');
    }

    /** Focal person; can always see the activity (scopeVisibleTo). */
    public function focalPerson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'focal_user_id');
    }

    /** User who created the activity; can always see it (scopeVisibleTo). */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** User who last edited the activity. */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Tasks that carry out this activity (tasks.pap_activity_id). */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'pap_activity_id');
    }
    /**
     * Activity progress: the average workflow progress of its tasks, leaving
     * out Cancelled tasks (countableTasks). Each task uses the same
     * definition as the task list and task page
     * (WorkflowProgressService::progressDetail). Uses eager-loaded tasks when
     * present and loads the missing workflow relations in one pass.
     */
    public function getProgressAttribute(): float
    {
        $tasks = $this->relationLoaded('tasks')
            ? $this->tasks
            : $this->tasks()->get();

        $tasks->loadMissing(\App\Services\WorkflowProgressService::PROGRESS_RELATIONS);

        $tasks = $tasks->reject(fn ($task) => $task->status?->name === 'Cancelled');

        if ($tasks->isEmpty()) {
            return 0;
        }

        $workflow = app(\App\Services\WorkflowProgressService::class);

        return round($tasks->avg(fn ($task) => $workflow->progress($task)), 2);
    }

    /* ------------------------------------------------------------------
     | Scopes
     * ------------------------------------------------------------------ */

    /**
     * Activities the user may see: the parent PAP is within the user's
     * PapScope (admins all, Sector Head sector, Division Head division,
     * Supervisor section, others own/assigned PAPs), or the user is the
     * activity's focal person or creator. Activities of a deleted PAP are
     * left to admins and the focal person / creator.
     */
    public function scopeVisibleTo(\Illuminate\Database\Eloquent\Builder $query, User $user): \Illuminate\Database\Eloquent\Builder
    {
        $scope = app(\App\Services\PapScope::class);

        if ($scope->isAdmin($user)) {
            return $query;
        }

        $table = $this->getTable();
        $userId = (int) $user->id;

        return $query->where(function (\Illuminate\Database\Eloquent\Builder $q) use ($scope, $user, $userId, $table) {
            $q->whereHas('pap', fn (\Illuminate\Database\Eloquent\Builder $pap) => $scope->applyToPaps($pap, $user))
                ->orWhere($table . '.focal_user_id', $userId)
                ->orWhere($table . '.created_by', $userId);
        });
    }

    /**
     * Activities whose schedule touches [start, end] (Y-m-d, either may be
     * null). An activity with no end date counts as open-ended.
     */
    public function scopeOverlapping(\Illuminate\Database\Eloquent\Builder $query, ?string $start, ?string $end): \Illuminate\Database\Eloquent\Builder
    {
        $table = $this->getTable();

        return $query
            ->when($start, fn ($q) => $q->where(fn ($w) => $w->whereNull($table . '.end_date')->orWhereDate($table . '.end_date', '>=', $start)))
            ->when($end, fn ($q) => $q->where(fn ($w) => $w->whereNull($table . '.start_date')->orWhereDate($table . '.start_date', '<=', $end)));
    }

    /* ------------------------------------------------------------------
     | Monitoring (reports). Use with ->with("tasks.status") to avoid N+1.
     * ------------------------------------------------------------------ */

    /** Monitoring statuses shown on reports, in display order. */
    public const MONITORING_STATUSES = ["Upcoming", "Ongoing", "Delayed", "Completed", "Deferred", "Cancelled"];

    /**
     * Tasks that count toward progress: everything except Cancelled. Uses
     * eager-loaded tasks when present, otherwise queries them with status.
     *
     * @return \Illuminate\Support\Collection<int, Task>
     */
    public function countableTasks(): \Illuminate\Support\Collection
    {
        $tasks = $this->relationLoaded("tasks") ? $this->tasks : $this->tasks()->with("status")->get();
        $tasks->loadMissing("status");

        return $tasks->reject(fn ($task) => $task->status?->name === "Cancelled")->values();
    }

    /**
     * Derived status for the Activity Monitoring report.
     *
     *  - Cancelled / Deferred  as recorded on the activity.
     *  - Completed  recorded as Completed, or every countable task is
     *               Completed and the end date has passed.
     *  - Delayed    not completed and the end date has passed, or any task
     *               is past due and still active.
     *  - Upcoming   start date is after today.
     *  - Ongoing    anything else.
     *
     * ActivityController::whereMonitoringStatus() repeats these rules in SQL
     * for the status filter; change both together (ActivityFilterTest
     * compares them).
     */
    public function monitoringStatus(?\Illuminate\Support\Carbon $today = null): string
    {
        $today ??= today();

        if (in_array($this->status, ["Cancelled", "Deferred"], true)) {
            return $this->status;
        }

        $tasks = $this->countableTasks();
        $allTasksDone = $tasks->isNotEmpty()
            && $tasks->every(fn ($task) => $task->status?->name === "Completed");

        if ($this->status === "Completed"
            || ($allTasksDone && ($this->end_date === null || $this->end_date->lt($today)))) {
            return "Completed";
        }

        // Only tasks still being worked on count as overdue; a Completed or
        // On Hold task past its due date does not make the activity Delayed.
        $hasOverdueTask = $tasks->contains(fn ($task) => $task->due_date !== null
            && $task->due_date->lt($today)
            && in_array($task->status?->name, ["Pending", "In Progress", "For Review", "For Revision"], true));

        if (($this->end_date !== null && $this->end_date->lt($today)) || $hasOverdueTask) {
            return "Delayed";
        }

        if ($this->start_date !== null && $this->start_date->gt($today)) {
            return "Upcoming";
        }

        return "Ongoing";
    }

    /**
     * Arguments for <x-status>: [status the component understands, label].
     * Maps a monitoringStatus() value onto the shared pill tones, e.g.
     * Delayed uses the Overdue tone.
     *
     * @return array{0:string, 1:string}
     */
    public static function monitoringPill(string $status): array
    {
        return match ($status) {
            "Completed" => ["Completed", "Completed"],
            "Delayed" => ["Overdue", "Delayed"],
            "Ongoing" => ["In Progress", "Ongoing"],
            "Deferred" => ["On Hold", "Deferred"],
            "Cancelled" => ["Cancelled", "Cancelled"],
            default => ["Pending", $status],
        };
    }
}
