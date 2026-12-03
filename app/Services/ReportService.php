<?php

namespace App\Services;

use App\Models\BudgetAllocation;
use App\Models\BudgetTransaction;
use App\Models\Document;
use App\Models\DocumentLink;
use App\Models\FiscalYear;
use App\Models\Pap;
use App\Models\PapActivity;
use App\Models\PapStatus;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The five BROMS monitoring reports. Each builder returns
 *   ['rows' => Collection<array>, 'totals' => ?array, ...extra]
 * of plain values; views format them and csvRows() flattens them for export.
 *
 * Scope: every query goes through PapScope (admins all, Sector Head sector,
 * Division Head division, Supervisor section or division, others own).
 *
 * Used by ReportController (/reports and /reports/{type}, permission
 * reports.view) for the on-screen, print and CSV versions. PapController and
 * ActivityController also use linkedDocuments() for their "Linked documents"
 * panels, and peso() / pct() / controlNo() are shared formatting helpers for
 * views, budget messages and the reminder commands. Task state rules
 * (open, overdue, current stage, who may open a task) come from
 * WorkflowProgressService so the reports match the dashboards.
 */
class ReportService
{
    /**
     * Report catalogue keyed by the {type} route segment. The hub page and
     * report headers read title / description / audience from here, and
     * exists() uses the keys to 404 unknown types.
     */
    public const TYPES = [
        'pap-accomplishment' => [
            'title' => 'PAP Accomplishment Report',
            'short' => 'PAP Accomplishment',
            'kind' => 'Physical',
            'description' => 'Activities and tasks completed under each PAP, with the physical accomplishment rate.',
            'audience' => 'Sector and Division Heads preparing the quarterly physical accomplishment report.',
        ],
        'activity-monitoring' => [
            'title' => 'Activity Monitoring Report',
            'short' => 'Activity Monitoring',
            'kind' => 'Physical',
            'description' => 'Every activity with its schedule, venue, monitoring status, task progress and next deadline.',
            'audience' => 'Division Heads and Supervisors tracking field activities week to week.',
        ],
        'task-completion' => [
            'title' => 'Task Completion Report',
            'short' => 'Task Completion',
            'kind' => 'Performance',
            'description' => 'Tasks assigned and completed per division, section or person, on-time rate and returns for revision.',
            'audience' => 'Supervisors and Division Heads reviewing staff workload and performance.',
        ],
        'overdue-tasks' => [
            'title' => 'Overdue Tasks Report',
            'short' => 'Overdue Tasks',
            'kind' => 'Follow-up',
            'description' => 'Active tasks past their due date, how many days late, and whose desk they are on.',
            'audience' => 'Supervisors following up late outputs before the weekly staff meeting.',
        ],
        'budget-utilization' => [
            'title' => 'Budget Utilization Report',
            'short' => 'Budget Utilization',
            'kind' => 'Financial',
            'description' => 'Allotment, obligations and disbursements per PAP and fund source, with utilization and disbursement rates.',
            'audience' => 'Sector Heads and the Budget and Accounting Section reconciling the financial accomplishment report.',
        ],
    ];

    /** Task Completion "Group by" options (filter value => column label). */
    public const GROUPINGS = [
        'person' => 'Person',
        'section' => 'Section',
        'division' => 'Division',
    ];

    /** Activity-log action written when a reviewer returns a task for revision. */
    public const RETURN_ACTION = 'Document Returned for Revision';

    /**
     * PapScope limits every query to what the viewer may see; the workflow
     * service supplies the active fiscal year and task state rules.
     */
    public function __construct(
        private PapScope $scope,
        private WorkflowProgressService $workflow,
    ) {}

    /**
     * A return for revision is logged two ways: reviewerAction writes
     * RETURN_ACTION; the reviews/{review}/status route writes
     * 'Reviewer Status Updated' with details.new_status = 'Returned'.
     * Used to count "Returned for Revision" on the Task Completion report.
     *
     * @param  object  $log  an activity-log row with `action` and array `details`
     */
    public static function isReturnLog($log): bool
    {
        if ($log->action === self::RETURN_ACTION) {
            return true;
        }

        return $log->action === 'Reviewer Status Updated'
            && (($log->details['new_status'] ?? null) === 'Returned');
    }

    /** Whether $type is one of the five report keys in TYPES. */
    public static function exists(string $type): bool
    {
        return array_key_exists($type, self::TYPES);
    }

    /* ------------------------------------------------------------------
     | Filters
     * ------------------------------------------------------------------ */

    /**
     * Normalised filters. Organisation filters outside the user's scope are
     * dropped, never trusted.
     *
     * Fiscal year defaults to the active one (else the latest); 'all' means
     * no fiscal-year filter. Dates are swapped when given in reverse order,
     * and a status not offered for this report is ignored.
     *
     * @return array{fiscal_year: ?FiscalYear, fiscal_year_id: int|string|null, office_id: ?int, division_id: ?int, organizational_unit_id: ?int, date_from: ?Carbon, date_to: ?Carbon, status: ?string, group_by: string}
     */
    public function filters(Request $request, User $user, string $type): array
    {
        $fiscalYearInput = $request->input('fiscal_year_id');

        // 'all' is an explicit choice; an empty value falls back to the
        // active fiscal year so the first visit shows the current year.
        if ($fiscalYearInput === 'all') {
            $fiscalYear = null;
        } elseif ($fiscalYearInput) {
            $fiscalYear = FiscalYear::find($fiscalYearInput);
        } else {
            $fiscalYear = $this->workflow->activeFiscalYear()
                ?? FiscalYear::orderByDesc('year')->first();
        }

        $officeIds = $this->scope->offices($user)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $divisionIds = $this->scope->divisions($user)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $sectionIds = $this->scope->sections($user)->pluck('id')->map(fn ($id) => (int) $id)->all();

        // An organisation id from the query string is used only when it is
        // one of the ids PapScope allows this user; anything else is null.
        $pick = function (string $key, array $allowed): ?int {
            $value = (int) request()->input($key);

            return $value && in_array($value, $allowed, true) ? $value : null;
        };

        // Unparseable dates are treated as "not set" instead of erroring.
        $date = function (string $key): ?Carbon {
            $value = request()->input($key);

            if (! $value) {
                return null;
            }

            try {
                return Carbon::parse($value)->startOfDay();
            } catch (\Throwable) {
                return null;
            }
        };

        $dateFrom = $date('date_from');
        $dateTo = $date('date_to');

        if ($dateFrom && $dateTo && $dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        $status = trim((string) $request->input('status', ''));
        $statusOptions = $this->statusOptions($type);

        $groupBy = (string) $request->input('group_by', 'person');

        return [
            'fiscal_year' => $fiscalYear,
            'fiscal_year_id' => $fiscalYearInput === 'all' ? 'all' : $fiscalYear?->id,
            'office_id' => $pick('office_id', $officeIds),
            'division_id' => $pick('division_id', $divisionIds),
            'organizational_unit_id' => $pick('organizational_unit_id', $sectionIds),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'status' => in_array($status, $statusOptions, true) ? $status : null,
            'group_by' => array_key_exists($groupBy, self::GROUPINGS) ? $groupBy : 'person',
        ];
    }

    /**
     * Values the Status filter offers for a report: PAP statuses for the PAP
     * and budget reports, derived activity statuses, all task statuses, or
     * only the active task statuses for Overdue Tasks.
     *
     * @return list<string>
     */
    public function statusOptions(string $type): array
    {
        return match ($type) {
            'pap-accomplishment', 'budget-utilization' => PapStatus::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->pluck('name')
                ->all(),
            'activity-monitoring' => PapActivity::MONITORING_STATUSES,
            'task-completion' => WorkflowProgressService::STATUSES,
            'overdue-tasks' => WorkflowProgressService::ACTIVE_STATUSES,
            default => [],
        };
    }

    /** What the date range means on each report (shown under the filter). */
    public function dateRangeNote(string $type): string
    {
        return match ($type) {
            'pap-accomplishment' => 'Counts activities scheduled in the range and tasks due in the range.',
            'activity-monitoring' => 'Shows activities whose schedule overlaps the range.',
            'task-completion', 'overdue-tasks' => 'Filters tasks by due date.',
            'budget-utilization' => 'Filters obligations and disbursements by transaction date. Allotment is always the full-year amount.',
            default => '',
        };
    }

    /**
     * One line naming every active filter, for report and print headers.
     * Organisation names are looked up through PapScope, so only units the
     * user may see can be named.
     */
    public function describeFilters(array $filters, User $user): string
    {
        $parts = [$filters['fiscal_year'] ? 'FY '.$filters['fiscal_year']->year : 'All fiscal years'];

        if ($filters['office_id']) {
            $parts[] = $this->scope->offices($user)->firstWhere('id', $filters['office_id'])?->name;
        }

        if ($filters['division_id']) {
            $parts[] = $this->scope->divisions($user)->firstWhere('id', $filters['division_id'])?->name;
        }

        if ($filters['organizational_unit_id']) {
            $parts[] = $this->scope->sections($user)->firstWhere('id', $filters['organizational_unit_id'])?->name;
        }

        if ($filters['date_from'] || $filters['date_to']) {
            $parts[] = ($filters['date_from']?->display() ?? 'start').' to '.($filters['date_to']?->display() ?? 'today');
        }

        if ($filters['status']) {
            $parts[] = 'Status: '.$filters['status'];
        }

        return implode(' · ', array_filter($parts));
    }

    /* ------------------------------------------------------------------
     | Shared queries
     * ------------------------------------------------------------------ */

    /**
     * PAPs in scope, narrowed by FY and organisation filters.
     *
     * $withStatusFilter false skips the PAP status filter, for reports whose
     * Status filter means something else (Activity Monitoring filters on
     * the derived activity status instead).
     */
    public function papQuery(User $user, array $filters, bool $withStatusFilter = true): Builder
    {
        $query = $this->scope->paps($user);

        if ($filters['fiscal_year']) {
            $query->where('paps.fiscal_year_id', $filters['fiscal_year']->id);
        }

        if ($filters['office_id']) {
            $query->whereHas('division', fn (Builder $q) => $q->where('office_id', $filters['office_id']));
        }

        if ($filters['division_id']) {
            $query->where('paps.division_id', $filters['division_id']);
        }

        // PAPs have no section column; a section filter means PAPs where a
        // section member is focal person or holds a task
        // (PapScope::papsForMembers).
        if ($filters['organizational_unit_id']) {
            $this->scope->papsForMembers($query, $this->scope->sectionMemberIds($filters['organizational_unit_id']));
        }

        if ($withStatusFilter && $filters['status']) {
            $query->whereHas('status', fn (Builder $q) => $q->where('name', $filters['status']));
        }

        return $query;
    }

    /**
     * Tasks in scope, narrowed by FY, organisation and due-date filters.
     * Status filtering is left to each report (Task Completion and Overdue
     * Tasks treat it differently).
     */
    public function taskQuery(User $user, array $filters): Builder
    {
        $query = $this->scope->applyToTasks(Task::query(), $user);

        // General tasks (no PAP) follow the fiscal year they were created
        // in, and the sector / division of the person who created them.
        if ($filters['fiscal_year']) {
            $fiscalYear = $filters['fiscal_year'];

            $query->where(function (Builder $q) use ($fiscalYear) {
                $q->whereHas('pap', fn (Builder $p) => $p->where('fiscal_year_id', $fiscalYear->id));

                if ($fiscalYear->start_date && $fiscalYear->end_date) {
                    $q->orWhere(fn (Builder $general) => $general
                        ->whereNull('tasks.pap_id')
                        ->whereBetween('tasks.created_at', [
                            $fiscalYear->start_date->copy()->startOfDay(),
                            $fiscalYear->end_date->copy()->endOfDay(),
                        ]));
                }
            });
        }

        if ($filters['office_id']) {
            $query->where(fn (Builder $q) => $q
                ->whereHas('pap.division', fn (Builder $d) => $d->where('office_id', $filters['office_id']))
                ->orWhere(fn (Builder $general) => $general
                    ->whereNull('tasks.pap_id')
                    ->whereHas('creator.division', fn (Builder $d) => $d->where('office_id', $filters['office_id']))));
        }

        if ($filters['division_id']) {
            $query->where(fn (Builder $q) => $q
                ->whereHas('pap', fn (Builder $p) => $p->where('division_id', $filters['division_id']))
                ->orWhere(fn (Builder $general) => $general
                    ->whereNull('tasks.pap_id')
                    ->whereHas('creator', fn (Builder $c) => $c->where('division_id', $filters['division_id']))));
        }

        if ($filters['organizational_unit_id']) {
            $this->scope->tasksForMembers($query, $this->scope->sectionMemberIds($filters['organizational_unit_id']));
        }

        if ($filters['date_from']) {
            $query->whereDate('tasks.due_date', '>=', $filters['date_from']);
        }

        if ($filters['date_to']) {
            $query->whereDate('tasks.due_date', '<=', $filters['date_to']);
        }

        return $query;
    }

    /**
     * Whether a schedule [start, end] overlaps the filter's date range. A
     * missing end (or start) is treated as a one-day schedule; an item with
     * no dates at all is excluded once any date filter is set.
     *
     * @param  Carbon|null  $start
     * @param  Carbon|null  $end
     */
    private function overlaps($start, $end, array $filters): bool
    {
        $from = $filters['date_from'];
        $to = $filters['date_to'];

        if (! $from && ! $to) {
            return true;
        }

        $start ??= $end;
        $end ??= $start;

        if (! $start) {
            return false;
        }

        return (! $to || $start->lte($to)) && (! $from || $end->gte($from));
    }

    /**
     * In-memory version of taskQuery()'s due-date filter, for tasks reached
     * through eager-loaded PAP relations. Tasks with no due date are left
     * out once a date filter is set.
     */
    private function dueInRange(Task $task, array $filters): bool
    {
        if (! $filters['date_from'] && ! $filters['date_to']) {
            return true;
        }

        if (! $task->due_date) {
            return false;
        }

        return (! $filters['date_from'] || $task->due_date->gte($filters['date_from']))
            && (! $filters['date_to'] || $task->due_date->lte($filters['date_to']));
    }

    /** $part as a percentage of $whole to one decimal; null when $whole is zero (shown as an em dash). */
    private static function percent(float|int $part, float|int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /** Peso amount for display, e.g. ₱1,250,000.00 (negatives as -₱...). */
    public static function peso(float|int|string|null $amount): string
    {
        $amount = (float) $amount;

        return ($amount < 0 ? '-' : '').'₱'.number_format(abs($amount), 2);
    }

    /** "62.5%" or an em dash when there is nothing to divide by. */
    public static function pct(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 1).'%';
    }

    /** The task's control number (Task::controlNumber), shared with the reminder commands. */
    public static function controlNo(Task $task): string
    {
        return $task->controlNumber();
    }

    /* ------------------------------------------------------------------
     | Linked documents (reverse of DocumentLink)
     * ------------------------------------------------------------------ */

    /**
     * Documents linked to a PAP directly or to any of the given tasks, that
     * the viewer may open (DocumentPolicy::view = documents.view and
     * Document::visibleTo). Each document carries `via`: the tasks it is
     * linked through (empty when it is linked to the PAP itself).
     *
     * $limit null lists them all (detail pages page them in the browser).
     *
     * @param  array<int>  $taskIds
     * @return Collection<int, Document>
     */
    public function linkedDocuments(User $user, ?Pap $pap, array $taskIds, ?int $limit = 25): Collection
    {
        // Without the documents permission the panel stays empty rather
        // than revealing which documents exist.
        if (! Gate::forUser($user)->allows('viewAny', Document::class)) {
            return collect();
        }

        $taskIds = array_values(array_unique(array_map('intval', $taskIds)));
        // related_type may hold the short key or the model class
        // (DocumentLink::TYPES), so match both spellings.
        $types = fn (string $key) => [$key, DocumentLink::TYPES[$key]];

        $links = DocumentLink::query()
            ->where(function (Builder $q) use ($pap, $taskIds, $types) {
                // Start false so each target is OR-ed in, and no target
                // matches nothing.
                $q->whereRaw('1 = 0');

                if ($pap) {
                    $q->orWhere(fn (Builder $w) => $w->whereIn('related_type', $types('pap'))->where('related_id', $pap->id));
                }

                if ($taskIds) {
                    $q->orWhere(fn (Builder $w) => $w->whereIn('related_type', $types('task'))->whereIn('related_id', $taskIds));
                }
            })
            ->get(['document_id', 'related_type', 'related_id']);

        if ($links->isEmpty()) {
            return collect();
        }

        $documents = Document::query()
            ->visibleTo($user)
            ->whereIn('id', $links->pluck('document_id')->unique()->values()->all())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->when($limit !== null, fn (Builder $q) => $q->limit($limit))
            ->get();

        $taskLinks = $links->filter(fn (DocumentLink $l) => $l->typeKey() === 'task');
        $tasks = Task::query()
            ->whereIn('id', $taskLinks->pluck('related_id')->unique()->values()->all() ?: [0])
            ->get()
            ->keyBy('id');

        return $documents->each(function (Document $document) use ($taskLinks, $tasks) {
            $document->setAttribute('via', $taskLinks
                ->where('document_id', $document->id)
                ->map(fn (DocumentLink $l) => $tasks->get((int) $l->related_id))
                ->filter()
                ->unique('id')
                ->values());
        })->values();
    }

    /* ------------------------------------------------------------------
     | Builders
     * ------------------------------------------------------------------ */

    /**
     * Run the builder for $type. Callers check exists() first; an unknown
     * type throws UnhandledMatchError. Some builders add keys: task-completion
     * adds group_by / group_label, budget-utilization adds by_fund.
     *
     * @return array{rows: Collection<int, array<string, mixed>>, totals: ?array<string, mixed>, by_fund?: Collection, group_by?: string, group_label?: string}
     */
    public function build(string $type, User $user, array $filters): array
    {
        return match ($type) {
            'pap-accomplishment' => $this->papAccomplishment($user, $filters),
            'activity-monitoring' => $this->activityMonitoring($user, $filters),
            'task-completion' => $this->taskCompletion($user, $filters),
            'overdue-tasks' => $this->overdueTasks($user, $filters),
            'budget-utilization' => $this->budgetUtilization($user, $filters),
        };
    }

    /**
     * a) Physical accomplishment per PAP.
     *
     * Physical % = activities Completed / activities planned, where
     * "planned" excludes Cancelled activities and "Completed" uses the same
     * derived status as the Activity Monitoring report. Task completion is
     * shown beside it (Completed tasks / tasks, Cancelled excluded).
     */
    public function papAccomplishment(User $user, array $filters): array
    {
        $today = today();

        $paps = $this->papQuery($user, $filters)
            ->with(['division', 'focalUser', 'status', 'activities.tasks.status', 'tasks.status'])
            ->orderBy('pap_code')
            ->get();

        $rows = $paps->map(function (Pap $pap) use ($filters, $today) {
            $activities = $pap->activities
                ->filter(fn (PapActivity $a) => $a->status !== 'Cancelled')
                ->filter(fn (PapActivity $a) => $this->overlaps($a->start_date, $a->end_date, $filters));

            $completedActivities = $activities
                ->filter(fn (PapActivity $a) => $a->monitoringStatus($today) === 'Completed')
                ->count();

            $tasks = $pap->tasks
                ->reject(fn (Task $t) => $t->status?->name === 'Cancelled')
                ->filter(fn (Task $t) => $this->dueInRange($t, $filters));

            $completedTasks = $tasks->filter(fn (Task $t) => $t->status?->name === 'Completed')->count();

            return [
                'pap_id' => $pap->id,
                'pap_code' => $pap->controlNumber(),
                'pap_name' => $pap->name,
                'division' => $pap->division?->name,
                'focal_person' => $pap->focalUser?->name,
                'status' => $pap->status?->name,
                'activities_total' => $activities->count(),
                'activities_completed' => $completedActivities,
                'tasks_total' => $tasks->count(),
                'tasks_completed' => $completedTasks,
                'physical_pct' => self::percent($completedActivities, $activities->count()),
                'task_pct' => self::percent($completedTasks, $tasks->count()),
            ];
        })->values();

        $activitiesTotal = $rows->sum('activities_total');
        $activitiesDone = $rows->sum('activities_completed');
        $tasksTotal = $rows->sum('tasks_total');
        $tasksDone = $rows->sum('tasks_completed');

        return [
            'rows' => $rows,
            'totals' => [
                'paps' => $rows->count(),
                'activities_total' => $activitiesTotal,
                'activities_completed' => $activitiesDone,
                'tasks_total' => $tasksTotal,
                'tasks_completed' => $tasksDone,
                'physical_pct' => self::percent($activitiesDone, $activitiesTotal),
                'task_pct' => self::percent($tasksDone, $tasksTotal),
            ],
        ];
    }

    /**
     * b) Activities with schedule, venue, derived status and next deadline.
     *
     * The Status filter applies to the derived monitoring status, not the
     * stored one, so it is applied after the rows are built. The next task
     * is the earliest-due active task; its link shows only when the viewer
     * may open it (WorkflowProgressService::canOpenTask).
     */
    public function activityMonitoring(User $user, array $filters): array
    {
        $today = today();
        $papIds = $this->papQuery($user, $filters, false)->select('paps.id');

        $activities = PapActivity::query()
            ->whereIn('pap_id', $papIds)
            ->with(['pap', 'focalPerson', 'tasks.status', 'tasks.assignee', 'tasks.assignments', 'tasks.reviews', 'tasks.pap.division'])
            // Unscheduled activities sort last.
            ->orderByRaw('start_date is null')
            ->orderBy('start_date')
            ->get()
            ->filter(fn (PapActivity $a) => $this->overlaps($a->start_date, $a->end_date, $filters));

        $rows = $activities->map(function (PapActivity $activity) use ($today, $user) {
            $status = $activity->monitoringStatus($today);
            $tasks = $activity->countableTasks();
            $completed = $tasks->filter(fn (Task $t) => $t->status?->name === 'Completed')->count();

            $nextTask = $tasks
                ->filter(fn (Task $t) => $t->due_date && in_array($t->status?->name, WorkflowProgressService::ACTIVE_STATUSES, true))
                ->sortBy(fn (Task $t) => $t->due_date->timestamp)
                ->first();

            return [
                'activity_id' => $activity->id,
                'title' => $activity->title,
                'pap_id' => $activity->pap_id,
                'pap_code' => $activity->pap?->controlNumber(),
                'location' => $activity->location,
                'start_date' => $activity->start_date,
                'end_date' => $activity->end_date,
                'quarter' => $activity->quarter,
                'focal_person' => $activity->focalPerson?->name,
                'status' => $status,
                'recorded_status' => $activity->status,
                'tasks_total' => $tasks->count(),
                'tasks_completed' => $completed,
                'task_pct' => self::percent($completed, $tasks->count()),
                'next_task_id' => $nextTask?->id,
                'next_task_can_open' => $nextTask ? $this->workflow->canOpenTask($user, $nextTask) : false,
                'next_task' => $nextTask?->title,
                'next_task_due' => $nextTask?->due_date,
                'next_task_overdue' => $nextTask ? $nextTask->due_date->lt($today) : false,
                'next_task_assignee' => $nextTask?->assignee?->name,
            ];
        });

        if ($filters['status']) {
            $rows = $rows->where('status', $filters['status']);
        }

        $rows = $rows->values();

        // Count per derived status, dropping statuses with no activities.
        $byStatus = collect(PapActivity::MONITORING_STATUSES)
            ->mapWithKeys(fn ($s) => [$s => $rows->where('status', $s)->count()])
            ->filter();

        return ['rows' => $rows, 'totals' => ['activities' => $rows->count(), 'by_status' => $byStatus->all()]];
    }

    /**
     * c) Completion per person, section or division (by the primary
     * assignee; tasks without an assignee are grouped as "Unassigned").
     *
     * On-time % = completed on or before the due date / completed tasks
     * that had a due date. Days to complete = completed_at minus start date
     * (created date when there is no start date). Returns = times a reviewer
     * returned the task for revision (from the task history).
     */
    public function taskCompletion(User $user, array $filters): array
    {
        $groupBy = $filters['group_by'];
        $today = today();

        $query = $this->taskQuery($user, $filters)
            ->with(['status', 'assignee.division', 'assignee.organizationalUnit', 'pap.division', 'creator.division', 'activityLogs']);

        // Cancelled tasks are left out unless the user filters on that
        // status explicitly.
        if ($filters['status']) {
            $query->whereHas('status', fn (Builder $q) => $q->where('name', $filters['status']));
        } else {
            $query->whereDoesntHave('status', fn (Builder $q) => $q->where('name', 'Cancelled'));
        }

        $tasks = $query->get();

        // Row identity and labels for a task under the chosen grouping:
        // type / id for drill-down links, key for grouping, name and parent
        // unit for display.
        $groupKey = function (Task $task) use ($groupBy): array {
            $assignee = $task->assignee;
            // A General task (no PAP) belongs to its creator's division,
            // as in taskQuery()'s division filter.
            $division = $task->pap_id ? $task->pap?->division : $task->creator?->division;

            return match ($groupBy) {
                'section' => [
                    'type' => 'section',
                    'id' => $assignee?->organizational_unit_id,
                    'key' => 's'.($assignee?->organizational_unit_id ?? 0),
                    'name' => $assignee?->organizationalUnit?->name ?? ($assignee ? 'No section' : 'Unassigned'),
                    'parent' => $assignee?->division?->name ?? $division?->name,
                ],
                // Division rows use the PAP's division (the creator's for a
                // General task), the same definition as the task list's
                // ?division= filter the row links to
                // (TaskController::applyTaskListFilters), so the drill-down
                // lists exactly the tasks the row counts.
                'division' => [
                    'type' => 'division',
                    'id' => $division?->id,
                    'key' => 'd'.($division?->id ?? 0),
                    'name' => $division?->name ?? 'No division',
                    'parent' => null,
                ],
                default => [
                    'type' => 'person',
                    'id' => $assignee?->id,
                    'key' => 'u'.($assignee?->id ?? 0),
                    'name' => $assignee?->name ?? 'Unassigned',
                    'parent' => $assignee?->organizationalUnit?->name ?? $assignee?->division?->name,
                ],
            };
        };

        $rows = $tasks
            ->groupBy(fn (Task $t) => $groupKey($t)['key'])
            ->map(function (Collection $group) use ($groupKey) {
                $meta = $groupKey($group->first());
                $completed = $group->filter(fn (Task $t) => $t->status?->name === 'Completed');
                $withDue = $completed->filter(fn (Task $t) => $t->due_date && $t->completed_at);
                $onTime = $withDue->filter(fn (Task $t) => $t->completed_at->copy()->startOfDay()->lte($t->due_date));

                $days = $completed
                    ->filter(fn (Task $t) => $t->completed_at)
                    ->map(function (Task $t) {
                        $start = $t->start_date ?? $t->created_at;

                        return $start ? max(0, $start->copy()->startOfDay()->diffInDays($t->completed_at->copy()->startOfDay())) : null;
                    })
                    ->filter(fn ($d) => $d !== null);

                $returns = $group->sum(fn (Task $t) => $t->activityLogs
                    ->filter(fn ($log) => self::isReturnLog($log))
                    ->count());

                return [
                    // group_type + group_id drive the drill-down links to the
                    // task list (?assignee= / ?division=); id is null for
                    // "Unassigned" and "No division".
                    'group_type' => $meta['type'],
                    'group_id' => $meta['id'] ? (int) $meta['id'] : null,
                    'name' => $meta['name'],
                    'parent' => $meta['parent'],
                    'assigned' => $group->count(),
                    'completed' => $completed->count(),
                    'open' => $group->filter(fn (Task $t) => $this->workflow->isOpen($t))->count(),
                    'overdue' => $group->filter(fn (Task $t) => $this->workflow->isOverdue($t))->count(),
                    'completion_pct' => self::percent($completed->count(), $group->count()),
                    'on_time_pct' => self::percent($onTime->count(), $withDue->count()),
                    'avg_days' => $days->isEmpty() ? null : round($days->avg(), 1),
                    'returns' => $returns,
                ];
            })
            // Alphabetical, with "Unassigned" always last.
            ->sortBy(fn ($row) => [$row['name'] === 'Unassigned' ? 1 : 0, $row['name']])
            ->values();

        // The overall on-time rate is recomputed from all tasks; averaging
        // the per-group percentages would weight small groups too heavily.
        $completedAll = $tasks->filter(fn (Task $t) => $t->status?->name === 'Completed');
        $withDueAll = $completedAll->filter(fn (Task $t) => $t->due_date && $t->completed_at);
        $onTimeAll = $withDueAll->filter(fn (Task $t) => $t->completed_at->copy()->startOfDay()->lte($t->due_date));

        return [
            'rows' => $rows,
            'group_by' => $groupBy,
            'group_label' => self::GROUPINGS[$groupBy],
            'totals' => [
                'assigned' => $rows->sum('assigned'),
                'completed' => $rows->sum('completed'),
                'open' => $rows->sum('open'),
                'overdue' => $rows->sum('overdue'),
                'completion_pct' => self::percent($rows->sum('completed'), $rows->sum('assigned')),
                'on_time_pct' => self::percent($onTimeAll->count(), $withDueAll->count()),
                'returns' => $rows->sum('returns'),
            ],
        ];
    }

    /**
     * d) Active tasks past due (Pending, In Progress, For Review, For
     * Revision). On Hold is left out: its clock is paused. Same definition
     * as the dashboards (WorkflowProgressService::overdue).
     *
     * Rows are sorted most days late first and carry the current workflow
     * stage and who it is waiting on, plus can_open / pap_can_view flags so
     * the view links only what the viewer may open.
     */
    public function overdueTasks(User $user, array $filters): array
    {
        $query = $this->workflow->overdue($this->taskQuery($user, $filters))
            ->with(array_merge(WorkflowProgressService::WORKFLOW_RELATIONS, ['assignee.organizationalUnit', 'pap.division', 'creator.division']));

        if ($filters['status']) {
            $query->whereHas('status', fn (Builder $q) => $q->where('name', $filters['status']));
        }

        $tasks = $query->get();

        // PAP codes link only when the viewer may open the PAP (paps.view and
        // PapScope); one query for the whole report.
        $visiblePapIds = Gate::forUser($user)->allows('paps.view')
            ? $this->scope->paps($user)
                ->whereIn('paps.id', $tasks->pluck('pap_id')->filter()->unique()->values()->all() ?: [0])
                ->pluck('paps.id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $rows = $tasks->map(function (Task $task) use ($user, $visiblePapIds) {
            $stage = $this->workflow->currentStage($task);

            return [
                'task_id' => $task->id,
                'control_no' => self::controlNo($task),
                'title' => $task->title,
                'pap_id' => $task->pap_id,
                'pap_code' => $task->pap?->controlNumber(),
                'pap_can_view' => in_array((int) $task->pap_id, $visiblePapIds, true),
                'activity_id' => $task->pap_activity_id,
                'activity' => $task->activity?->title,
                'division' => $task->pap?->division?->name ?? ($task->pap_id ? null : $task->creator?->division?->name),
                'assignee' => $task->assignee?->name,
                'section' => $task->assignee?->organizationalUnit?->name,
                'priority' => $task->priority,
                'status' => $task->status?->name,
                'due_date' => $task->due_date,
                'days_overdue' => $this->workflow->daysOverdue($task),
                'stage' => $stage['label'],
                'waiting_on' => $stage['waiting_on'],
                'can_open' => $this->workflow->canOpenTask($user, $task),
            ];
        })->sortByDesc('days_overdue')->values();

        return [
            'rows' => $rows,
            'totals' => [
                'tasks' => $rows->count(),
                'over_7' => $rows->where('days_overdue', '>', 7)->count(),
                'over_30' => $rows->where('days_overdue', '>', 30)->count(),
            ],
        ];
    }

    /**
     * e) Allotment vs obligations vs disbursements per budget line.
     *
     * Utilization % = obligations / allotment.
     * Disbursement rate = disbursements / obligations.
     *
     * Reads budget_allocations and sums budget_transactions per line; the
     * date range narrows transactions only. Also returns `by_fund`, the
     * same figures totalled per fund source.
     */
    public function budgetUtilization(User $user, array $filters): array
    {
        $papIds = $this->papQuery($user, $filters)->select('paps.id');

        // withSum() constraint for one transaction type within the date range.
        $sumFor = function (string $type) use ($filters) {
            return function ($q) use ($type, $filters) {
                $q->where('type', $type);

                if ($filters['date_from']) {
                    $q->whereDate('transaction_date', '>=', $filters['date_from']);
                }

                if ($filters['date_to']) {
                    $q->whereDate('transaction_date', '<=', $filters['date_to']);
                }
            };
        };

        $lines = BudgetAllocation::query()
            ->whereIn('pap_id', $papIds)
            // Lines without their own fiscal year follow their PAP's, which
            // papQuery() has already filtered.
            ->when($filters['fiscal_year'], fn ($q) => $q->where(function ($inner) use ($filters) {
                $inner->whereNull('budget_allocations.fiscal_year_id')
                    ->orWhere('budget_allocations.fiscal_year_id', $filters['fiscal_year']->id);
            }))
            ->with(['pap', 'fundSource'])
            ->withSum(['transactions as obligations_sum' => $sumFor(BudgetTransaction::OBLIGATION)], 'amount')
            ->withSum(['transactions as disbursements_sum' => $sumFor(BudgetTransaction::DISBURSEMENT)], 'amount')
            ->get()
            ->sortBy(fn (BudgetAllocation $line) => [$line->pap?->pap_code, $line->fundSource?->name, $line->expense_class, $line->id]);

        $rows = $lines->map(function (BudgetAllocation $line) {
            $allotment = round((float) $line->allocated_amount, 2);
            $obligations = round((float) $line->obligations_sum, 2);
            $disbursements = round((float) $line->disbursements_sum, 2);

            return [
                'allocation_id' => $line->id,
                'pap_id' => $line->pap_id,
                'pap_code' => $line->pap?->controlNumber(),
                'pap_name' => $line->pap?->name,
                'fund_source' => $line->fundSource?->code ?: $line->fundSource?->name,
                'fund_source_name' => $line->fundSource?->name,
                'expense_class' => $line->expense_class,
                'object_code' => $line->object_code,
                'particulars' => $line->particulars,
                'allotment' => $allotment,
                'obligations' => $obligations,
                'disbursements' => $disbursements,
                'unobligated' => round($allotment - $obligations, 2),
                'utilization_pct' => self::percent($obligations, $allotment),
                'disbursement_pct' => self::percent($disbursements, $obligations),
            ];
        })->values();

        $byFund = $rows->groupBy('fund_source')->map(fn (Collection $g, $fund) => [
            'fund_source' => $fund,
            'fund_source_name' => $g->first()['fund_source_name'],
            'allotment' => round($g->sum('allotment'), 2),
            'obligations' => round($g->sum('obligations'), 2),
            'disbursements' => round($g->sum('disbursements'), 2),
            'utilization_pct' => self::percent($g->sum('obligations'), $g->sum('allotment')),
            'disbursement_pct' => self::percent($g->sum('disbursements'), $g->sum('obligations')),
        ])->sortBy('fund_source')->values();

        $allotment = round($rows->sum('allotment'), 2);
        $obligations = round($rows->sum('obligations'), 2);
        $disbursements = round($rows->sum('disbursements'), 2);

        return [
            'rows' => $rows,
            'by_fund' => $byFund,
            'totals' => [
                'allotment' => $allotment,
                'obligations' => $obligations,
                'disbursements' => $disbursements,
                'unobligated' => round($allotment - $obligations, 2),
                'utilization_pct' => self::percent($obligations, $allotment),
                'disbursement_pct' => self::percent($disbursements, $obligations),
            ],
        ];
    }

    /* ------------------------------------------------------------------
     | CSV
     * ------------------------------------------------------------------ */

    /** Download name, e.g. broms_overdue-tasks_FY2026_2026-11-23.csv (Manila date). */
    public function csvFilename(string $type, array $filters): string
    {
        $fy = $filters['fiscal_year'] ? 'FY'.$filters['fiscal_year']->year : 'FYall';

        return 'broms_'.$type.'_'.$fy.'_'.now('Asia/Manila')->format('Y-m-d').'.csv';
    }

    /**
     * Header row plus data rows. Amounts are plain numbers with two
     * decimals so Excel can total them; the peso sign is in the header.
     * Formula-like text is neutralised later by ReportController::csvCell.
     *
     * @return array<int, array<int, string|int|float|null>>
     */
    public function csvRows(string $type, array $report): array
    {
        $money = fn ($v) => number_format((float) $v, 2, '.', '');
        $pct = fn ($v) => $v === null ? '' : number_format((float) $v, 1, '.', '');
        $date = fn ($v) => $v ? $v->format('Y-m-d') : '';

        $rows = $report['rows'];

        return match ($type) {
            'pap-accomplishment' => array_merge(
                [['PAP Code', 'PAP', 'Division', 'Focal Person', 'Status', 'Activities', 'Activities Completed', 'Physical %', 'Tasks', 'Tasks Completed', 'Task Completion %']],
                $rows->map(fn ($r) => [
                    $r['pap_code'], $r['pap_name'], $r['division'], $r['focal_person'], $r['status'],
                    $r['activities_total'], $r['activities_completed'], $pct($r['physical_pct']),
                    $r['tasks_total'], $r['tasks_completed'], $pct($r['task_pct']),
                ])->all()
            ),
            'activity-monitoring' => array_merge(
                [['Activity', 'PAP Code', 'Location', 'Start', 'End', 'Quarter', 'Focal Person', 'Status', 'Tasks', 'Tasks Completed', 'Task Progress %', 'Next Due Task', 'Next Due Date', 'Next Task Assignee']],
                $rows->map(fn ($r) => [
                    $r['title'], $r['pap_code'], $r['location'], $date($r['start_date']), $date($r['end_date']),
                    $r['quarter'] ? 'Q'.$r['quarter'] : '', $r['focal_person'], $r['status'],
                    $r['tasks_total'], $r['tasks_completed'], $pct($r['task_pct']),
                    $r['next_task'], $date($r['next_task_due']), $r['next_task_assignee'],
                ])->all()
            ),
            'task-completion' => array_merge(
                [[$report['group_label'], 'Unit', 'Assigned', 'Completed', 'Open', 'Overdue', 'Completion %', 'On-time %', 'Avg Days to Complete', 'Returned for Revision']],
                $rows->map(fn ($r) => [
                    $r['name'], $r['parent'], $r['assigned'], $r['completed'], $r['open'], $r['overdue'],
                    $pct($r['completion_pct']), $pct($r['on_time_pct']),
                    $r['avg_days'] === null ? '' : number_format($r['avg_days'], 1, '.', ''), $r['returns'],
                ])->all()
            ),
            'overdue-tasks' => array_merge(
                [['Control No.', 'Task', 'PAP Code', 'Activity', 'Division', 'Assignee', 'Section', 'Priority', 'Status', 'Due Date', 'Days Overdue', 'Workflow Stage', 'Waiting On']],
                $rows->map(fn ($r) => [
                    // General tasks (no PAP) say so, as on screen (<x-general-badge>).
                    $r['control_no'], $r['title'], $r['pap_id'] ? $r['pap_code'] : 'General', $r['activity'], $r['division'], $r['assignee'],
                    $r['section'], $r['priority'], $r['status'], $date($r['due_date']), $r['days_overdue'],
                    $r['stage'], $r['waiting_on'],
                ])->all()
            ),
            'budget-utilization' => array_merge(
                [['PAP Code', 'PAP', 'Fund Source', 'Expense Class', 'Object Code', 'Particulars', 'Allotment (₱)', 'Obligations (₱)', 'Disbursements (₱)', 'Unobligated Balance (₱)', 'Utilization %', 'Disbursement Rate %']],
                $rows->map(fn ($r) => [
                    $r['pap_code'], $r['pap_name'], $r['fund_source'], $r['expense_class'], $r['object_code'], $r['particulars'],
                    $money($r['allotment']), $money($r['obligations']), $money($r['disbursements']), $money($r['unobligated']),
                    $pct($r['utilization_pct']), $pct($r['disbursement_pct']),
                ])->all(),
                [[
                    'TOTAL', '', '', '', '', '',
                    $money($report['totals']['allotment']), $money($report['totals']['obligations']),
                    $money($report['totals']['disbursements']), $money($report['totals']['unobligated']),
                    $pct($report['totals']['utilization_pct']), $pct($report['totals']['disbursement_pct']),
                ]]
            ),
        };
    }
}
