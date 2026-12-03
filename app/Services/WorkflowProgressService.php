<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskReview;
use App\Models\TaskRouting;
use App\Models\TaskStatus;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One place that answers the workflow questions every dashboard asks, so
 * the same word means the same number on every screen.
 *
 * Definitions (keep these in sync with the dashboard copy):
 *
 *  - Open task       status is not Completed and not Cancelled (On Hold counts as open).
 *  - Active task     status is Pending, In Progress, For Review or For Revision.
 *  - In review       task status is "For Review".
 *  - Returned        task status is "For Revision".
 *  - Overdue         an active task whose due_date is before today
 *                    (On Hold is excluded because its clock is paused).
 *  - Active step     the first workflow group (review_order) that is not
 *                    satisfied (isGroupSatisfied): rule "all" needs every
 *                    review Completed / Not Applicable, rule "any" needs one
 *                    Completed review, and every required external routing
 *                    must be Completed. TaskController uses these same
 *                    methods (activeGroup, evaluateCompletion).
 *  - Progress        progressDetail(), per workflow group. Task::progress
 *                    and PapActivity::progress use it.
 *  - Pending review  a task_reviews row with status Pending or Received that
 *                    belongs to the task's active step, where that step has
 *                    been forwarded ("Workflow Group Forwarded" log), and the
 *                    task is not For Revision. This is exactly the set the
 *                    My Work review tab (my-work.reviews) lists and the set
 *                    TaskController::reviewerAction lets a reviewer act on.
 *  - Up next review  same as a pending review, except the active step has not
 *                    been forwarded yet and the task is For Review: the
 *                    reviewer will receive it once the assignee forwards it.
 *
 * Organisation-level counts (division, sector, section, office) are limited
 * to the active fiscal year's PAPs. Personal queues (my reviews, my tasks)
 * are not, so they always agree with the My Work tabs (Waiting for my
 * review, Assigned to me).
 *
 * Used by DashboardController / DashboardMetrics, TaskController, ReportService,
 * the reminder commands, Task / PapActivity progress and other task-facing
 * pages. Relies on PapScope for organisational visibility and on the Task,
 * TaskReview, TaskRouting, TaskActivityLog, TaskStatus and FiscalYear models.
 * Per-instance caches (fiscal year, user roles, divisions, sections) mean one
 * instance should serve one request, not live across requests.
 */
class WorkflowProgressService
{
    public const STATUSES = [
        'Pending',
        'In Progress',
        'For Review',
        'For Revision',
        'On Hold',
        'Completed',
        'Cancelled',
    ];

    public const CLOSED_STATUSES = ['Completed', 'Cancelled'];

    public const ACTIVE_STATUSES = ['Pending', 'In Progress', 'For Review', 'For Revision'];

    public const PENDING_REVIEW_STATUSES = ['Pending', 'Received'];

    public const FINISHED_ITEM_STATUSES = ['Completed', 'Not Applicable'];

    public const FORWARDED_ACTION = 'Workflow Group Forwarded';

    /**
     * Relations needed to work out a task's active step without N+1 queries.
     */
    public const WORKFLOW_RELATIONS = [
        'status',
        'pap',
        'activity',
        'assignee',
        'reviews.reviewer',
        'reviews.workflowStep',
        'routings.workflowStep',
        'routings.destinationDivision',
        'routings.destinationOffice',
        'activityLogs',
    ];

    /**
     * Relations progress() reads. Eager-load these on task lists.
     */
    public const PROGRESS_RELATIONS = [
        'status',
        'reviews.workflowStep',
        'routings.workflowStep',
    ];

    private bool $fiscalYearResolved = false;

    private ?FiscalYear $fiscalYear = null;

    /* ------------------------------------------------------------------
     | Context
     * ------------------------------------------------------------------ */

    /**
     * The fiscal year with status Active (newest year if several are marked
     * Active), or null when none is. Looked up once per service instance.
     */
    public function activeFiscalYear(): ?FiscalYear
    {
        if (! $this->fiscalYearResolved) {
            $this->fiscalYear = FiscalYear::where('status', 'Active')
                ->orderByDesc('year')
                ->first();
            $this->fiscalYearResolved = true;
        }

        return $this->fiscalYear;
    }

    /** "FY 2026"-style label of the active fiscal year, or null when none is active. */
    public function fiscalYearLabel(): ?string
    {
        $fiscalYear = $this->activeFiscalYear();

        return $fiscalYear ? 'FY '.$fiscalYear->year : null;
    }

    /**
     * URL of the task list for a status.
     *
     * TaskController@index filters by ?status=<status name>.
     */
    public function taskListUrl(?string $status = null): string
    {
        return route('tasks.index', array_filter(['status' => $status]));
    }

    /**
     * Whether TaskController@index filters by ?status=. While false, views
     * must not render a status-labelled count as a link to the task list
     * (the label would promise a filtered list the page cannot show).
     * It is true because taskListUrl() passes ?status= and
     * TaskController@index honours it; set it back to false only if that
     * filter is removed.
     */
    public const STATUS_FILTER = true;

    /** Whether views may link status-labelled counts to the filtered task list (see STATUS_FILTER). */
    public function supportsStatusFilter(): bool
    {
        return self::STATUS_FILTER;
    }

    /* ------------------------------------------------------------------
     | Access (mirror of TaskController::canAccessTask)
     * ------------------------------------------------------------------ */

    /** @var array<int, Collection<int, string>> */
    private array $roleNamesByUser = [];

    /**
     * Whether $user may open tasks.show for $task. Must match
     * TaskController::canAccessTask so dashboards never link to a 403:
     * creator, primary or co-assignee, any reviewer, admins, Sector Heads in
     * their own sector, and Division Heads in their own division. General
     * tasks (no PAP) are open to the people on them, admins and the Division
     * Head of the creator's division only. Uses loaded relations when
     * present.
     */
    public function canOpenTask(User $user, Task $task): bool
    {
        $userId = (int) $user->id;

        if ((int) $task->created_by === $userId || (int) $task->assigned_to === $userId) {
            return true;
        }

        $isReviewer = $task->relationLoaded('reviews')
            ? $task->reviews->contains(fn ($review) => (int) $review->reviewer_id === $userId)
            : $task->reviews()->where('reviewer_id', $userId)->exists();

        if ($isReviewer) {
            return true;
        }

        $roles = $this->roleNamesByUser[$userId] ??= $user->roles()->pluck('name');

        if ($roles->contains(fn ($name) => in_array($name, Roles::ADMIN, true))) {
            return true;
        }

        // Sector Heads: only tasks whose PAP belongs to a division in their
        // sector (office), matching PapScope::applyToTasks('sector').
        if ($roles->contains('Sector Head') && $user->office_id) {
            $taskOfficeId = $task->pap?->division?->office_id;

            if ($taskOfficeId && (int) $taskOfficeId === (int) $user->office_id) {
                return true;
            }
        }

        // General tasks (no PAP): besides the people on the task and
        // admins, only the Division Head of the creator's division.
        if ($task->isGeneral()) {
            if (! $roles->contains('Division Head') || ! $user->division_id) {
                return $this->isOnTask($task, $userId);
            }

            $creatorDivisionId = $this->creatorDivisionId($task);

            return ($creatorDivisionId && (int) $creatorDivisionId === (int) $user->division_id)
                || $this->isOnTask($task, $userId);
        }

        if ($roles->contains('Division Head')) {
            $taskDivisionId = $task->pap?->division_id;

            if (! $user->division_id || ! $taskDivisionId) {
                return true;
            }

            if ((int) $user->division_id === (int) $taskDivisionId) {
                return true;
            }
        }

        if ($roles->contains('Supervisor') && $this->supervisorCoversTask($user, $task)) {
            return true;
        }

        return $this->isOnTask($task, $userId);
    }

    /** Co-assignee check (creator, primary assignee and reviewers are checked first). */
    private function isOnTask(Task $task, int $userId): bool
    {
        return $task->relationLoaded('assignments')
            ? $task->assignments->contains(fn ($assignment) => (int) $assignment->user_id === $userId)
            : $task->assignments()->where('user_id', $userId)->exists();
    }

    /** @var array<int, int|null> division_id by user id (task creators) */
    private array $divisionByUser = [];

    /** Division of the task's creator (General tasks are scoped by it). */
    public function creatorDivisionId(Task $task): ?int
    {
        $creatorId = (int) $task->created_by;

        if (! $creatorId) {
            return null;
        }

        if ($task->relationLoaded('creator')) {
            return $task->creator?->division_id ? (int) $task->creator->division_id : null;
        }

        if (! array_key_exists($creatorId, $this->divisionByUser)) {
            $division = User::whereKey($creatorId)->value('division_id');
            $this->divisionByUser[$creatorId] = $division ? (int) $division : null;
        }

        return $this->divisionByUser[$creatorId];
    }

    /**
     * Limit a task query to rows $user can open: the user's PapScope
     * (admins all, Sector Head sector, Division Head division, Supervisor
     * section) plus tasks they created, are primary or co-assignee of, or
     * review. Every row passes canOpenTask(), so a list built on this never
     * links to a 403.
     */
    public function openableTasks(User $user, ?Builder $query = null): Builder
    {
        $query ??= Task::query();
        $scope = app(PapScope::class);

        if ($scope->isAdmin($user)) {
            return $query;
        }

        $userId = (int) $user->id;
        $scoped = $scope->applyToTasks(Task::query(), $user)->select('tasks.id');

        return $query->where(function (Builder $q) use ($userId, $scoped) {
            $q->whereIn('tasks.id', $scoped)
                ->orWhere('tasks.created_by', $userId)
                ->orWhere('tasks.assigned_to', $userId)
                ->orWhereHas('assignments', fn (Builder $a) => $a->where('user_id', $userId))
                ->orWhereHas('reviews', fn (Builder $r) => $r->where('reviewer_id', $userId));
        });
    }

    /** @var array<int, int|null> organizational_unit_id by user id */
    private array $unitByUser = [];

    /**
     * Supervisor branch of TaskController::supervisorCoversTask: the primary
     * assignee or any co-assignee is in the supervisor's section; with no
     * section, the task's PAP is in the supervisor's division.
     */
    private function supervisorCoversTask(User $user, Task $task): bool
    {
        if (! $user->organizational_unit_id) {
            $taskDivisionId = $task->pap?->division_id;

            return $user->division_id && $taskDivisionId
                && (int) $user->division_id === (int) $taskDivisionId;
        }

        $ids = ($task->relationLoaded('assignments')
                ? $task->assignments->pluck('user_id')
                : $task->assignments()->pluck('user_id'))
            ->push($task->assigned_to)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $missing = $ids->reject(fn ($id) => array_key_exists($id, $this->unitByUser))->all();

        if ($missing !== []) {
            $units = User::whereIn('id', $missing)->pluck('organizational_unit_id', 'id');

            foreach ($missing as $id) {
                $this->unitByUser[$id] = $units[$id] ?? null;
            }
        }

        $unitId = (int) $user->organizational_unit_id;

        return $ids->contains(fn ($id) => (int) ($this->unitByUser[$id] ?? 0) === $unitId);
    }

    /* ------------------------------------------------------------------
     | Task scopes (all return a fresh Eloquent builder)
     * ------------------------------------------------------------------ */

    /**
     * Tasks assigned to any of the given users, as primary assignee or
     * through task_assignments. Not limited to a fiscal year.
     */
    public function tasksAssignedTo(int|array $userIds): Builder
    {
        $userIds = array_values(array_unique(array_map('intval', (array) $userIds)));

        return Task::query()->where(function (Builder $query) use ($userIds) {
            $query->whereIn('assigned_to', $userIds)
                ->orWhereHas('assignments', function (Builder $assignmentQuery) use ($userIds) {
                    $assignmentQuery->whereIn('user_id', $userIds);
                });
        });
    }

    /** Every task in the active fiscal year. */
    public function officeTasks(): Builder
    {
        return $this->limitToFiscalYear(Task::query());
    }

    /**
     * Tasks whose PAP belongs to the division, in the active fiscal year.
     * With $withGeneral, also General tasks (no PAP) created by someone in
     * the division: the Division Head's view (PapScope 'division',
     * canOpenTask). Supervisors do not get them.
     */
    public function divisionTasks(?int $divisionId, bool $withGeneral = false): Builder
    {
        $query = Task::query()->where(function (Builder $scoped) use ($divisionId, $withGeneral) {
            $scoped->whereHas('pap', function (Builder $papQuery) use ($divisionId) {
                $papQuery->where('division_id', $divisionId);
            });

            if ($withGeneral && $divisionId) {
                $scoped->orWhere(fn (Builder $general) => $this->whereGeneralFromDivision($general, $divisionId));
            }
        });

        return $this->limitToFiscalYear($query);
    }

    /** General tasks (no PAP) whose creator is in the division. */
    public function whereGeneralFromDivision(Builder $query, int $divisionId): Builder
    {
        return $query->whereNull('tasks.pap_id')
            ->whereHas('creator', fn (Builder $creator) => $creator->where('division_id', $divisionId));
    }

    /**
     * Tasks whose PAP belongs to a division of the sector (offices table),
     * in the active fiscal year. Without a sector, falls back to the office.
     */
    public function sectorTasks(?int $officeId): Builder
    {
        if (! $officeId) {
            return $this->officeTasks();
        }

        $query = Task::query()->whereHas('pap.division', function (Builder $divisionQuery) use ($officeId) {
            $divisionQuery->where('office_id', $officeId);
        });

        return $this->limitToFiscalYear($query);
    }

    /**
     * Section scope for a Supervisor.
     *
     * Rule: a task belongs to the section when its primary assignee or any
     * co-assignee has users.organizational_unit_id = the supervisor's section.
     * If the supervisor has no section, the division rule is used instead
     * (task's PAP division = supervisor's division).
     *
     * @return array{query: Builder, members: Collection, rule: string}
     */
    public function sectionScope(User $user): array
    {
        if ($user->organizational_unit_id) {
            $members = User::with(['roles', 'position'])
                ->where('organizational_unit_id', $user->organizational_unit_id)
                ->orderBy('name')
                ->get();

            $memberIds = $members->pluck('id')->all() ?: [0];

            // General tasks are not section work (PapScope 'section'): a
            // Supervisor cannot open them unless on the task, so they are
            // left out of the section's lists and counts.
            return [
                'query' => $this->limitToFiscalYear($this->tasksAssignedTo($memberIds)->whereNotNull('tasks.pap_id')),
                'members' => $members,
                'rule' => 'section',
            ];
        }

        $members = User::with(['roles', 'position'])
            ->where('division_id', $user->division_id)
            ->orderBy('name')
            ->get();

        return [
            'query' => $this->divisionTasks($user->division_id),
            'members' => $members,
            'rule' => 'division',
        ];
    }

    /**
     * Restrict a task query to the active fiscal year's PAPs. Tasks with no
     * PAP are kept so they are not silently dropped from every count.
     */
    public function limitToFiscalYear(Builder $query): Builder
    {
        $fiscalYear = $this->activeFiscalYear();

        if (! $fiscalYear) {
            return $query;
        }

        return $query->where(function (Builder $scoped) use ($fiscalYear) {
            $scoped->whereNull('tasks.pap_id')
                ->orWhereHas('pap', function (Builder $papQuery) use ($fiscalYear) {
                    $papQuery->where('fiscal_year_id', $fiscalYear->id);
                });
        });
    }

    /* ------------------------------------------------------------------
     | Counts
     * ------------------------------------------------------------------ */

    /**
     * All headline numbers for a scope, computed from one query so they can
     * never disagree with each other.
     *
     * @return array{total:int, open:int, active:int, in_review:int, returned:int, overdue:int, by_status:array<string,int>}
     */
    public function summary(Builder $scope): array
    {
        $tasks = (clone $scope)
            ->with('status')
            ->get(['tasks.id', 'tasks.status_id', 'tasks.due_date']);

        return $this->summarize($tasks);
    }

    /**
     * Same as summary(), for a collection of tasks with status loaded.
     */
    public function summarize(Collection $tasks): array
    {
        $byStatus = array_fill_keys(self::STATUSES, 0);

        foreach ($tasks as $task) {
            $name = $task->status?->name;

            if ($name !== null) {
                $byStatus[$name] = ($byStatus[$name] ?? 0) + 1;
            }
        }

        return [
            'total' => $tasks->count(),
            'open' => $tasks->filter(fn ($task) => $this->isOpen($task))->count(),
            'active' => $tasks->filter(fn ($task) => $this->isActive($task))->count(),
            'in_review' => $byStatus['For Review'],
            'returned' => $byStatus['For Revision'],
            'overdue' => $tasks->filter(fn ($task) => $this->isOverdue($task))->count(),
            'by_status' => $byStatus,
        ];
    }

    /** Open task: not Completed or Cancelled (On Hold counts as open). Needs status loaded. */
    public function isOpen(Task $task): bool
    {
        return ! in_array($task->status?->name, self::CLOSED_STATUSES, true);
    }

    /** Active task: Pending, In Progress, For Review or For Revision. Needs status loaded. */
    public function isActive(Task $task): bool
    {
        return in_array($task->status?->name, self::ACTIVE_STATUSES, true);
    }

    /**
     * Active task whose due date is before today. On Hold is not active, so
     * a paused task never counts as overdue.
     */
    public function isOverdue(Task $task): bool
    {
        return $this->isActive($task)
            && $task->due_date !== null
            && $task->due_date->lt(today());
    }

    /** Whole days past due (0 when not overdue). */
    public function daysOverdue(Task $task): int
    {
        if (! $this->isOverdue($task)) {
            return 0;
        }

        return (int) $task->due_date->diffInDays(today());
    }

    /** Builder: tasks in review (status For Review). */
    public function inReview(Builder $scope): Builder
    {
        return (clone $scope)->whereHas('status', fn (Builder $q) => $q->where('name', 'For Review'));
    }

    /** Builder: tasks returned for revision (status For Revision). */
    public function returned(Builder $scope): Builder
    {
        return (clone $scope)->whereHas('status', fn (Builder $q) => $q->where('name', 'For Revision'));
    }

    /** Builder: overdue tasks, oldest due date first. */
    public function overdue(Builder $scope): Builder
    {
        return (clone $scope)
            ->whereNotNull('tasks.due_date')
            ->whereDate('tasks.due_date', '<', today())
            ->whereHas('status', fn (Builder $q) => $q->whereIn('name', self::ACTIVE_STATUSES))
            ->orderBy('tasks.due_date');
    }

    /** Builder: active tasks due from today through the next $days days. */
    public function dueWithin(Builder $scope, int $days = 7): Builder
    {
        return (clone $scope)
            ->whereNotNull('tasks.due_date')
            ->whereDate('tasks.due_date', '>=', today())
            ->whereDate('tasks.due_date', '<=', today()->addDays($days))
            ->whereHas('status', fn (Builder $q) => $q->whereIn('name', self::ACTIVE_STATUSES))
            ->orderBy('tasks.due_date');
    }

    /* ------------------------------------------------------------------
     | Workflow steps
     * ------------------------------------------------------------------ */

    /** Sorted distinct review_order values from reviews and routings. */
    public function workflowOrders(Task $task): Collection
    {
        return $task->reviews
            ->pluck('review_order')
            ->merge($task->routings->pluck('review_order'))
            ->filter(fn ($order) => $order !== null)
            ->map(fn ($order) => (int) $order)
            ->unique()
            ->sort()
            ->values();
    }

    /**
     * Internal reviews and external routings of one workflow group.
     *
     * @return array{reviews: Collection<int, TaskReview>, routings: Collection<int, TaskRouting>}
     */
    public function groupItems(Task $task, int $order): array
    {
        return [
            'reviews' => $task->reviews
                ->filter(fn ($review) => (int) $review->review_order === $order)
                ->values(),
            'routings' => $task->routings
                ->filter(fn ($routing) => (int) $routing->review_order === $order)
                ->values(),
        ];
    }

    /**
     * The group's completion rule, from the workflow step of its internal
     * reviews: "any" (one reviewer is enough) or "all" (the default).
     */
    public function completionRule(Task $task, int $order): string
    {
        $rule = $this->groupItems($task, $order)['reviews']
            ->map(fn ($review) => $review->workflowStep?->completion_rule)
            ->filter()
            ->first();

        return $rule === 'any' ? 'any' : 'all';
    }

    /**
     * Whether a group must be finished before the task can complete. A group
     * is optional only when every item in it comes from a workflow step
     * marked is_required = false; items without a step count as required.
     */
    public function isGroupRequired(Task $task, int $order): bool
    {
        $items = $this->groupItems($task, $order);

        return $items['reviews']->concat($items['routings'])
            ->contains(fn ($item) => $this->itemIsRequired($item));
    }

    /**
     * Whether one workflow group is done:
     *
     *  - Internal reviews, rule "all": every review is Completed or Not Applicable.
     *  - Internal reviews, rule "any": at least one review is Completed (or the
     *    whole step was waived: every review is Not Applicable).
     *  - External routings: every required routing is Completed. Routings from
     *    a step marked not required never hold the group back.
     */
    public function isGroupSatisfied(Task $task, int $order): bool
    {
        $items = $this->groupItems($task, $order);
        $reviews = $items['reviews'];

        $internalDone = true;

        if ($reviews->isNotEmpty()) {
            $finished = fn ($review) => in_array($review->status, self::FINISHED_ITEM_STATUSES, true);

            // A Returned review holds an "any" group open: the document went
            // back for revision, so another reviewer's approval cannot close it.
            $internalDone = $this->completionRule($task, $order) === 'any'
                ? ($reviews->contains(fn ($review) => $review->status === 'Completed')
                        && ! $reviews->contains(fn ($review) => $review->status === 'Returned'))
                    || $reviews->every(fn ($review) => $review->status === 'Not Applicable')
                : $reviews->every($finished);
        }

        $externalDone = $items['routings']
            ->filter(fn ($routing) => $this->itemIsRequired($routing))
            ->every(fn ($routing) => in_array($routing->status, self::FINISHED_ITEM_STATUSES, true));

        return $internalDone && $externalDone;
    }

    /** The first workflow group that is not satisfied, or null when all are. */
    public function activeGroup(Task $task): ?int
    {
        foreach ($this->workflowOrders($task) as $order) {
            if (! $this->isGroupSatisfied($task, $order)) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Same as activeGroup(). Kept for existing callers.
     */
    public function activeOrder(Task $task): ?int
    {
        return $this->activeGroup($task);
    }

    /**
     * Whether every required workflow group is satisfied. A task with no
     * workflow groups is never auto-completed.
     */
    public function workflowComplete(Task $task): bool
    {
        $orders = $this->workflowOrders($task);

        return $orders->isNotEmpty()
            && $orders->every(fn ($order) => ! $this->isGroupRequired($task, $order)
                || $this->isGroupSatisfied($task, $order));
    }

    /**
     * Facts the task page needs about the active group.
     *
     * @return array{order:?int, has_internal:bool, has_external:bool, forwarded:bool, label:string}
     */
    public function activeGroupSummary(Task $task): array
    {
        $order = $this->activeGroup($task);

        if ($order === null) {
            return [
                'order' => null,
                'has_internal' => false,
                'has_external' => false,
                'forwarded' => false,
                'label' => 'Workflow Completed',
            ];
        }

        $items = $this->groupItems($task, $order);
        $hasInternal = $items['reviews']->isNotEmpty();
        $hasExternal = $items['routings']->isNotEmpty();

        return [
            'order' => $order,
            'has_internal' => $hasInternal,
            'has_external' => $hasExternal,
            'forwarded' => $this->isForwarded($task, $order),
            'label' => match (true) {
                $hasInternal && $hasExternal => 'Internal Review and External Routing',
                $hasInternal => 'Internal Review',
                default => 'External Routing',
            },
        ];
    }

    /**
     * Apply the workflow rules after a review or routing changed, inside one
     * transaction:
     *
     *  1. In every "any" group with a Completed review, the other reviewers'
     *     Pending / Received reviews become Not Applicable (they no longer
     *     need to act), so the next group becomes active.
     *  2. When every required group is satisfied, open reviews left in
     *     optional groups become Not Applicable and the task is marked
     *     Completed (with completed_at and a "Task Completed" log).
     *
     * Cancelled, already Completed and For Revision tasks are left alone.
     *
     * @return array{not_applicable:int, completed:bool}
     */
    public function evaluateCompletion(Task $task, ?int $actorId = null): array
    {
        return DB::transaction(function () use ($task, $actorId) {
            $task->load([
                'status',
                'reviews.workflowStep',
                'reviews.reviewer',
                'routings.workflowStep',
            ]);

            $result = ['not_applicable' => 0, 'completed' => false];

            // Closed tasks are left alone, and nothing auto-completes while the
            // document is out for revision (a Returned review is still open).
            if (in_array($task->status?->name, self::CLOSED_STATUSES, true)
                || $task->status?->name === 'For Revision') {
                return $result;
            }

            foreach ($this->workflowOrders($task) as $order) {
                if ($this->completionRule($task, $order) !== 'any') {
                    continue;
                }

                $reviews = $this->groupItems($task, $order)['reviews'];
                $completedBy = $reviews->first(fn ($review) => $review->status === 'Completed');

                if (! $completedBy) {
                    continue;
                }

                $result['not_applicable'] += $this->closeOpenReviews(
                    $task,
                    $reviews,
                    $actorId,
                    'Completed by '.($completedBy->reviewer?->name ?? 'another reviewer').' (one approval is enough for this step).',
                    $order
                );
            }

            if (! $this->workflowComplete($task)) {
                return $result;
            }

            foreach ($this->workflowOrders($task) as $order) {
                if ($this->isGroupRequired($task, $order) || $this->isGroupSatisfied($task, $order)) {
                    continue;
                }

                $result['not_applicable'] += $this->closeOpenReviews(
                    $task,
                    $this->groupItems($task, $order)['reviews'],
                    $actorId,
                    'Optional step closed: every required step is done.',
                    $order
                );
            }

            $completedStatus = TaskStatus::where('name', 'Completed')->first();

            if (! $completedStatus) {
                return $result;
            }

            $task->forceFill([
                'status_id' => $completedStatus->id,
                'completed_at' => $task->completed_at ?? now(),
            ])->save();

            $task->setRelation('status', $completedStatus);

            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => $actorId,
                'action' => 'Task Completed',
                'details' => [
                    'message' => 'Every required review step and external routing is done.',
                    'completed_at' => now()->toDateTimeString(),
                ],
            ]);

            $result['completed'] = true;

            return $result;
        });
    }

    /**
     * Mark the Pending / Received reviews in $reviews Not Applicable and log
     * it once for the group. Returns how many were changed.
     */
    private function closeOpenReviews(Task $task, Collection $reviews, ?int $actorId, string $remarks, int $order): int
    {
        $open = $reviews->filter(fn ($review) => in_array($review->status, self::PENDING_REVIEW_STATUSES, true));

        if ($open->isEmpty()) {
            return 0;
        }

        foreach ($open as $review) {
            $review->forceFill([
                'status' => 'Not Applicable',
                'remarks' => $remarks,
                'reviewed_at' => now(),
            ])->save();
        }

        TaskActivityLog::create([
            'task_id' => $task->id,
            'user_id' => $actorId,
            'action' => 'Reviews Marked Not Applicable',
            'details' => [
                'review_order' => $order,
                'reviewer_ids' => $open->pluck('reviewer_id')->values()->all(),
                'reviewers' => $open->map(fn ($review) => $review->reviewer?->name)->filter()->values()->all(),
                'remarks' => $remarks,
            ],
        ]);

        return $open->count();
    }

    /**
     * Whether a review or routing must be finished for its group to count.
     * Items with no workflow step, or whose step was deleted, are treated as
     * required; only a step explicitly marked is_required = false is optional.
     *
     * @param  TaskReview|TaskRouting  $item
     */
    private function itemIsRequired($item): bool
    {
        if (! $item->workflow_step_id) {
            return true;
        }

        $step = $item->workflowStep;

        return $step === null || $step->is_required !== false;
    }

    /* ------------------------------------------------------------------
     | Progress (one definition for task list, task page, dashboards and
     | activity progress)
     * ------------------------------------------------------------------ */

    /**
     * Workflow progress of a task, 0-100, by workflow group:
     *
     *  - A Completed task is 100.
     *  - Each group counts equally. A satisfied group is 100. An unfinished
     *    group averages its parts: the internal reviews (rule "all": average
     *    of the reviews; rule "any": the furthest review) and each required
     *    routing. A review or routing scores 100 when Completed or Not
     *    Applicable, 50 when Received, 0 otherwise.
     *  - A task with no workflow groups is 0 until it is Completed.
     *
     * @return array{percent:int, groups_done:int, groups_total:int}
     */
    public function progressDetail(Task $task): array
    {
        $orders = $this->workflowOrders($task);
        $isCompleted = $task->status?->name === 'Completed';

        if ($orders->isEmpty()) {
            return ['percent' => $isCompleted ? 100 : 0, 'groups_done' => 0, 'groups_total' => 0];
        }

        $done = 0;
        $scores = [];

        foreach ($orders as $order) {
            if ($this->isGroupSatisfied($task, $order)) {
                $done++;
                $scores[] = 100;

                continue;
            }

            $items = $this->groupItems($task, $order);
            $parts = [];

            if ($items['reviews']->isNotEmpty()) {
                $reviewScores = $items['reviews']->map(fn ($review) => $this->itemScore($review->status));

                $parts[] = $this->completionRule($task, $order) === 'any'
                    ? $reviewScores->max()
                    : $reviewScores->avg();
            }

            foreach ($items['routings']->filter(fn ($routing) => $this->itemIsRequired($routing)) as $routing) {
                $parts[] = $this->itemScore($routing->status);
            }

            $scores[] = $parts === [] ? 0 : array_sum($parts) / count($parts);
        }

        $percent = $isCompleted ? 100 : (int) round(array_sum($scores) / count($scores));

        return [
            'percent' => max(0, min(100, $percent)),
            'groups_done' => $isCompleted ? $orders->count() : $done,
            'groups_total' => $orders->count(),
        ];
    }

    /** Workflow progress percent (see progressDetail()). */
    public function progress(Task $task): int
    {
        return $this->progressDetail($task)['percent'];
    }

    /** Progress score of one review or routing status: finished 100, Received 50, otherwise 0. */
    private function itemScore(?string $status): int
    {
        return match ($status) {
            'Completed', 'Not Applicable' => 100,
            'Received' => 50,
            default => 0,
        };
    }

    /**
     * Whether the assignee has forwarded workflow group $order to its
     * reviewers, i.e. a "Workflow Group Forwarded" activity log exists for
     * that review_order. Reads $task->activityLogs (lazy-loaded if missing;
     * eager-load it, e.g. via WORKFLOW_RELATIONS, on lists to avoid N+1).
     */
    public function isForwarded(Task $task, int $order): bool
    {
        return $task->activityLogs->contains(function ($log) use ($order) {
            return $log->action === self::FORWARDED_ACTION
                && (int) data_get($log->details, 'review_order') === $order;
        });
    }

    /**
     * Where a task is in its workflow, for display.
     *
     * @return array{order:?int, steps:int, forwarded:bool, reviewers:Collection, destinations:Collection, label:string, waiting_on:string}
     */
    public function currentStage(Task $task): array
    {
        $task->loadMissing(self::WORKFLOW_RELATIONS);

        $orders = $this->workflowOrders($task);
        $order = $this->activeOrder($task);

        $base = [
            'order' => $order,
            'steps' => $orders->count(),
            'forwarded' => false,
            'reviewers' => collect(),
            'destinations' => collect(),
        ];

        if ($orders->isEmpty()) {
            return $base + ['label' => 'No review steps', 'waiting_on' => ''];
        }

        if ($order === null) {
            return $base + ['label' => 'All '.$orders->count().' steps done', 'waiting_on' => ''];
        }

        $forwarded = $this->isForwarded($task, $order);

        $reviewers = $task->reviews
            ->filter(fn ($review) => (int) $review->review_order === $order
                && in_array($review->status, self::PENDING_REVIEW_STATUSES, true))
            ->map(fn ($review) => [
                'id' => $review->reviewer_id,
                'name' => $review->reviewer?->name ?? 'Unassigned reviewer',
                'status' => $review->status,
            ])
            ->values();

        $destinations = $task->routings
            ->filter(fn ($routing) => (int) $routing->review_order === $order
                && ! in_array($routing->status, array_merge(self::FINISHED_ITEM_STATUSES, ['Cancelled']), true))
            ->map(fn ($routing) => [
                'name' => $this->routingDestinationName($routing),
                'status' => $routing->status,
            ])
            ->values();

        $stepLabel = 'Step '.($orders->search($order) + 1).' of '.$orders->count();
        $statusName = $task->status?->name;

        // Not yet submitted, paused or cancelled: the workflow step is not the news.
        if (in_array($statusName, ['Pending', 'In Progress'], true)) {
            $waitingOn = $task->assignee?->name ?? 'the assignee';

            return $base + ['label' => 'Not submitted · with '.$waitingOn, 'waiting_on' => $waitingOn];
        }

        if (in_array($statusName, ['On Hold', 'Cancelled'], true)) {
            return $base + ['label' => $statusName.' at '.strtolower($stepLabel), 'waiting_on' => ''];
        }

        if ($statusName === 'For Revision') {
            $waitingOn = $task->assignee?->name ?? 'the assignee';
            $label = $stepLabel.' · returned to '.$waitingOn;
        } elseif (! $forwarded) {
            $waitingOn = $task->assignee?->name ?? 'the assignee';
            $label = $stepLabel.' · not yet forwarded';
        } else {
            $holders = $reviewers->pluck('name')->merge($destinations->pluck('name'))->unique();
            $waitingOn = $holders->isEmpty() ? 'Unassigned' : $holders->implode(', ');
            $label = $stepLabel.' · with '.$waitingOn;
        }

        return array_merge($base, [
            'forwarded' => $forwarded,
            'reviewers' => $reviewers,
            'destinations' => $destinations,
            'label' => $label,
            'waiting_on' => $waitingOn,
        ]);
    }

    /**
     * Display name of an external routing's destination: the linked division
     * or office, else the free-text receiving_office, else a placeholder.
     *
     * @param  TaskRouting  $routing
     */
    private function routingDestinationName($routing): string
    {
        $name = match ($routing->destination_type) {
            'division' => $routing->destinationDivision?->name,
            'office' => $routing->destinationOffice?->name,
            default => null,
        };

        return $name ?? $routing->receiving_office ?? 'Unassigned destination';
    }

    /* ------------------------------------------------------------------
     | Reviews
     * ------------------------------------------------------------------ */

    /**
     * Pending reviews (see class definition), newest task activity first.
     *
     * @param  int|array|null  $reviewerIds  null = any reviewer
     * @param  Builder|null  $taskScope  limit to tasks in this scope
     * @return Collection<int, TaskReview>
     */
    public function pendingReviews(int|array|null $reviewerIds = null, ?Builder $taskScope = null): Collection
    {
        return $this->candidateReviews($reviewerIds, $taskScope, true)
            ->filter(function (TaskReview $review) {
                $task = $review->task;

                if (! $task || $task->status?->name === 'For Revision') {
                    return false;
                }

                $order = $this->activeOrder($task);

                return $order !== null
                    && (int) $review->review_order === $order
                    && $this->isForwarded($task, $order);
            })
            ->values();
    }

    /** Count of pending reviews for one user. Same number as My Work > Waiting for my review. */
    public function pendingReviewCountFor(int $userId): int
    {
        return $this->pendingReviews($userId)->unique('task_id')->count();
    }

    /**
     * Reviews that will reach the reviewer once the assignee forwards the
     * active step. Only tasks already submitted (status For Review).
     *
     * @return Collection<int, TaskReview>
     */
    public function upNextReviews(int|array|null $reviewerIds = null, ?Builder $taskScope = null): Collection
    {
        return $this->candidateReviews($reviewerIds, $taskScope, false)
            ->filter(function (TaskReview $review) {
                $task = $review->task;

                if (! $task || $task->status?->name !== 'For Review') {
                    return false;
                }

                $order = $this->activeOrder($task);

                return $order !== null
                    && (int) $review->review_order === $order
                    && ! $this->isForwarded($task, $order);
            })
            ->values();
    }

    /** How long a review has been waiting, in whole days. */
    public function daysWaiting(TaskReview $review): int
    {
        $task = $review->task;
        $order = (int) $review->review_order;

        $forwardedAt = $task?->activityLogs
            ->filter(fn ($log) => $log->action === self::FORWARDED_ACTION
                && (int) data_get($log->details, 'review_order') === $order)
            ->max('created_at');

        $since = $review->received_at ?? ($forwardedAt ? Carbon::parse($forwardedAt) : $review->updated_at);

        return $since ? max(0, (int) $since->copy()->startOfDay()->diffInDays(today())) : 0;
    }

    /**
     * Pending / Received reviews (with their task's workflow relations loaded)
     * that pendingReviews() and upNextReviews() then filter by active step.
     * $requireForwardLog pre-filters in SQL to tasks with at least one
     * forward log; the per-group check still happens in PHP. Results are
     * de-duplicated per task and reviewer.
     *
     * @param  int|array<int, int>|null  $reviewerIds  null = any reviewer
     * @return Collection<int, TaskReview>
     */
    private function candidateReviews(int|array|null $reviewerIds, ?Builder $taskScope, bool $requireForwardLog): Collection
    {
        $relations = collect(self::WORKFLOW_RELATIONS)
            ->map(fn ($relation) => 'task.'.$relation)
            ->push('reviewer')
            ->all();

        $query = TaskReview::with($relations)
            ->whereIn('status', self::PENDING_REVIEW_STATUSES)
            // A soft-deleted task keeps its review rows; leave them out.
            ->whereHas('task');

        if ($reviewerIds !== null) {
            $query->whereIn('reviewer_id', array_map('intval', (array) $reviewerIds) ?: [0]);
        }

        if ($taskScope !== null) {
            $query->whereIn('task_id', (clone $taskScope)->select('tasks.id'));
        }

        if ($requireForwardLog) {
            $query->whereHas('task.activityLogs', fn (Builder $q) => $q->where('action', self::FORWARDED_ACTION));
        }

        return $query->get()->unique(fn ($review) => $review->task_id.':'.$review->reviewer_id);
    }

    /* ------------------------------------------------------------------
     | Workload
     * ------------------------------------------------------------------ */

    /**
     * Per-person workload for a list of users.
     *
     * @param  Collection<int, User>  $users
     * @param  Builder|null  $scope  limit the tasks counted (e.g. a division)
     * @return Collection<int, array{user:User, open:int, in_review:int, returned:int, overdue:int, completed:int}>
     */
    public function workload(Collection $users, ?Builder $scope = null): Collection
    {
        $userIds = $users->pluck('id')->all();

        if (empty($userIds)) {
            return collect();
        }

        $query = $scope ? clone $scope : Task::query();

        $tasks = $query
            ->where(function (Builder $q) use ($userIds) {
                $q->whereIn('assigned_to', $userIds)
                    ->orWhereHas('assignments', fn (Builder $a) => $a->whereIn('user_id', $userIds));
            })
            ->with(['status', 'assignments'])
            ->get();

        return $users->map(function (User $user) use ($tasks) {
            $mine = $tasks->filter(fn ($task) => (int) $task->assigned_to === (int) $user->id
                || $task->assignments->contains('user_id', $user->id));

            $summary = $this->summarize($mine);

            return [
                'user' => $user,
                'open' => $summary['open'],
                'in_review' => $summary['in_review'],
                'returned' => $summary['returned'],
                'overdue' => $summary['overdue'],
                'completed' => $summary['by_status']['Completed'],
            ];
        })->values();
    }

    /* ------------------------------------------------------------------
     | Presentation helpers
     * ------------------------------------------------------------------ */

    /** "1 review" / "3 reviews". */
    public static function plural(int $count, string $singular, ?string $plural = null): string
    {
        return $count.' '.($count === 1 ? $singular : ($plural ?? $singular.'s'));
    }
}
