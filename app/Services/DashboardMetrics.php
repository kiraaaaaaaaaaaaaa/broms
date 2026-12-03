<?php

namespace App\Services;

use App\Models\BudgetAllocation;
use App\Models\BudgetTransaction;
use App\Models\Division;
use App\Models\Document;
use App\Models\DocumentAccessLog;
use App\Models\GoogleDriveSetting;
use App\Models\PapActivity;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskType;
use App\Models\User;
use App\Models\WorkflowTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Numbers for the role dashboards that are not plain task counts:
 * document readiness per activity, the sector's per-division comparison,
 * staff workload by section and the administrator's system console.
 * Task counts themselves come from WorkflowProgressService so every page
 * uses one definition of "open", "overdue" and "in review".
 *
 * Used by DashboardController. Callers pass in already-scoped queries
 * (activities, tasks, PAPs) for the viewer's sector / division / section;
 * the link helpers (canViewPap, canViewActivity, can_open on readiness
 * cells) apply the same visibility rules as the pages they link to, so a
 * dashboard never links to a page the viewer would get a 403 on.
 */
class DashboardMetrics
{
    /** Readiness grid columns, in the order the office prepares them. */
    public const READINESS_COLUMNS = [
        'concept_note' => 'Concept Note',
        'apf' => 'APF',
        'memo' => 'Memo',
        'par' => 'PAR',
    ];

    /**
     * Task types (task_types.title, compared whole and case-insensitive)
     * that fill each readiness column. A task counts only through its
     * task type; the task's own title is never read.
     */
    public const READINESS_TASK_TYPES = [
        'concept_note' => ['Concept Note'],
        'apf' => ['Activity Proposal Form (APF)', 'Activity Proposal Form', 'APF'],
        'memo' => ['Memorandum', 'Memo'],
        'par' => ['Post-Activity Report (PAR)', 'Post-Activity Report', 'PAR'],
    ];

    /** document_access_logs actions that change a record (not views or prints). */
    public const DOCUMENT_CHANGE_ACTIONS = ['update', 'delete'];

    public function __construct(private WorkflowProgressService $progress)
    {
    }

    /* ------------------------------------------------------------------
     | Document readiness
     * ------------------------------------------------------------------ */

    /**
     * task_type_id => readiness column, from the task_types table.
     *
     * @return array<int, string>
     */
    public function readinessTypeMap(): array
    {
        $lookup = [];

        foreach (self::READINESS_TASK_TYPES as $column => $titles) {
            foreach ($titles as $title) {
                $lookup[mb_strtolower($title)] = $column;
            }
        }

        $map = [];

        foreach (TaskType::query()->get(['id', 'title']) as $type) {
            $column = $lookup[mb_strtolower(trim((string) $type->title))] ?? null;

            if ($column !== null) {
                $map[(int) $type->id] = $column;
            }
        }

        return $map;
    }

    /**
     * One row per activity: the latest task of each readiness type, its
     * status, its control number and whether the viewer may open it.
     *
     * With no limit (division dashboard) every activity of the fiscal year
     * is listed by start date. With a limit (office and sector dashboards)
     * the rows are the activities starting soonest, then the most recently
     * started; on equal dates the least ready activity comes first. Use
     * readinessActivityCount() for the untruncated total.
     */
    public function documentReadiness(Builder $activityQuery, User $viewer, ?int $limit = null): Collection
    {
        $typeMap = $this->readinessTypeMap();
        // [0] matches no task type, so activities still list (with empty
        // cells) when none of the readiness task types exist yet.
        $typeIds = array_keys($typeMap) ?: [0];

        $activities = $this->readinessScope($activityQuery)
            ->with([
                'tasks' => fn ($q) => $q->whereIn('task_type_id', $typeIds),
                'tasks.status',
            ])
            ->orderByRaw('CASE WHEN start_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        // Latest task per readiness column, before any permission check.
        $rows = $activities->map(function (PapActivity $activity) use ($typeMap) {
            $cells = array_fill_keys(array_keys(self::READINESS_COLUMNS), null);

            foreach ($activity->tasks->sortByDesc(fn (Task $task) => [$task->created_at, $task->id]) as $task) {
                $column = $typeMap[(int) $task->task_type_id] ?? null;

                if ($column !== null && $cells[$column] === null) {
                    $cells[$column] = $task;
                }
            }

            return [
                'activity' => $activity,
                'cells' => $cells,
                'ready' => collect($cells)->filter(fn ($task) => $task && $task->status?->name === 'Completed')->count(),
            ];
        });

        if ($limit !== null) {
            $today = today()->toDateString();

            $rows = $rows
                ->sortBy(function (array $row) use ($today) {
                    $start = $row['activity']->start_date?->toDateString();

                    if ($start === null) {
                        return [2, 0, $row['ready'], $row['activity']->id];
                    }

                    $days = (int) abs(today()->diffInDays($row['activity']->start_date, false));

                    // Upcoming (today or later) nearest first, then past ones
                    // most recent first.
                    return [$start >= $today ? 0 : 1, $days, $row['ready'], $row['activity']->id];
                })
                ->take(max(0, $limit));
        }

        $rows = $rows->values();

        // Only the rows shown need the PAP and what canOpenTask reads.
        $shown = new EloquentCollection($rows->pluck('activity')->all());
        $shown->load('pap');
        $tasks = new EloquentCollection(
            $rows->flatMap(fn (array $row) => array_values(array_filter($row['cells'])))->all()
        );
        $tasks->load(['pap', 'reviews', 'assignments']);

        return $rows->map(function (array $row) use ($viewer) {
            $activity = $row['activity'];

            $cells = array_map(fn (?Task $task) => $task === null ? null : [
                'id' => $task->id,
                'title' => $task->title,
                'control_no' => self::taskControlNo($task),
                'status' => $task->status?->name ?? 'Pending',
                'can_open' => $this->progress->canOpenTask($viewer, $task),
            ], $row['cells']);

            return [
                'activity_id' => $activity->id,
                'activity_title' => $activity->title,
                'pap_id' => $activity->pap_id,
                'pap_code' => $activity->pap?->pap_code,
                'pap_name' => $activity->pap?->name ?? 'No PAP assigned',
                'ready' => $row['ready'],
                'categories' => $cells,
            ];
        })->values();
    }

    /** Activities documentReadiness() would list without a limit. */
    public function readinessActivityCount(Builder $activityQuery): int
    {
        return $this->readinessScope($activityQuery)->count();
    }

    /** Activities of PAPs in the active fiscal year (all when none is active). */
    private function readinessScope(Builder $activityQuery): Builder
    {
        $fiscalYear = $this->progress->activeFiscalYear();

        return $activityQuery->when(
            $fiscalYear,
            fn ($q) => $q->whereHas('pap', fn ($p) => $p->where('fiscal_year_id', $fiscalYear->id))
        );
    }

    /** TSK-2026-0012: the same number My Work and the task page show. */
    public static function taskControlNo(Task $task): string
    {
        return $task->controlNumber();
    }

    /* ------------------------------------------------------------------
     | Workload by section
     * ------------------------------------------------------------------ */

    /**
     * WorkflowProgressService::workload() rows grouped by the person's
     * section; people without a section come last.
     *
     * Each group also carries has_section (false for the "No section
     * assigned" group); totals holds open, in_review, returned and overdue.
     *
     * @return Collection<int, array{section:string, rows:Collection, totals:array}>
     */
    public function workloadBySection(Collection $workload): Collection
    {
        return $workload
            ->groupBy(fn ($row) => $row['user']->organizationalUnit?->name ?? '')
            ->map(fn (Collection $rows, $section) => [
                'section' => $section !== '' ? $section : 'No section assigned',
                'has_section' => $section !== '',
                'rows' => $rows->sortByDesc(fn ($row) => [$row['overdue'], $row['open']])->values(),
                'totals' => [
                    'open' => $rows->sum('open'),
                    'in_review' => $rows->sum('in_review'),
                    'returned' => $rows->sum('returned'),
                    'overdue' => $rows->sum('overdue'),
                ],
            ])
            ->sortBy(fn ($group) => [$group['has_section'] ? 0 : 1, $group['section']])
            ->values();
    }

    /* ------------------------------------------------------------------
     | Sector: divisions side by side
     * ------------------------------------------------------------------ */

    /**
     * Per-division comparison for a sector.
     *
     * Physical % = average PAP progress (same rule as "PAP implementation").
     * Financial utilization % = obligations / allotment, from the budget
     * lines and ORS ledger (same formula as the Budget Utilization report).
     * Documents overdue = Document::overdue() currently held in the division.
     *
     * @param  Collection<int, Division>  $divisions
     * @param  Collection  $paps     Pap models of the active fiscal year
     * @param  Collection  $papRows  rows from the dashboard's PAP table (id, division_id, progress)
     * @param  Builder     $taskScope  the sector's task scope
     */
    public function divisionComparison(Collection $divisions, Collection $paps, Collection $papRows, Builder $taskScope): array
    {
        $divisionIds = $divisions->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Cloned so the caller's scope can be reused for other counts.
        $tasks = (clone $taskScope)->with(['status', 'pap:id,division_id'])->get();
        $money = $this->budgetByDivision($paps);
        $overdueDocuments = $this->overdueDocumentsByDivision($divisionIds);

        $rows = $divisions->map(function (Division $division) use ($tasks, $papRows, $money, $overdueDocuments) {
            $id = (int) $division->id;
            $divisionPaps = $papRows->filter(fn ($row) => (int) $row['division_id'] === $id);
            $summary = $this->progress->summarize(
                $tasks->filter(fn (Task $task) => (int) $task->pap?->division_id === $id)->values()
            );
            $allotment = $money[$id]['allotment'] ?? 0.0;
            $obligations = $money[$id]['obligations'] ?? 0.0;

            return [
                'id' => $id,
                'code' => $division->code,
                'name' => $division->name,
                'paps' => $divisionPaps->count(),
                'physical' => $divisionPaps->isEmpty() ? null : round((float) $divisionPaps->avg('progress'), 1),
                'allotment' => $allotment,
                'obligations' => $obligations,
                'utilization' => self::percent($obligations, $allotment),
                'open' => $summary['open'],
                'overdue' => $summary['overdue'],
                'documents_overdue' => $overdueDocuments[$id] ?? 0,
            ];
        })->values();

        $allotment = round($rows->sum('allotment'), 2);
        $obligations = round($rows->sum('obligations'), 2);
        $withPaps = $papRows->filter(fn ($row) => in_array((int) $row['division_id'], $divisionIds, true));

        return [
            'rows' => $rows,
            'totals' => [
                'paps' => $rows->sum('paps'),
                'physical' => $withPaps->isEmpty() ? null : round((float) $withPaps->avg('progress'), 1),
                'allotment' => $allotment,
                'obligations' => $obligations,
                'utilization' => self::percent($obligations, $allotment),
                'open' => $rows->sum('open'),
                'overdue' => $rows->sum('overdue'),
                'documents_overdue' => $rows->sum('documents_overdue'),
            ],
        ];
    }

    /**
     * Allotment and obligations per division for the given PAPs. Budget
     * lines with no fiscal year count with their PAP's year, as in
     * ReportService::budgetUtilization().
     *
     * @return array<int, array{allotment: float, obligations: float}>
     */
    public function budgetByDivision(Collection $paps): array
    {
        if ($paps->isEmpty()) {
            return [];
        }

        $divisionByPap = $paps->mapWithKeys(fn ($pap) => [(int) $pap->id => (int) $pap->division_id]);
        $fiscalYear = $this->progress->activeFiscalYear();

        $lines = BudgetAllocation::query()
            ->whereIn('pap_id', $divisionByPap->keys()->all())
            ->when($fiscalYear, fn ($q) => $q->where(function ($inner) use ($fiscalYear) {
                $inner->whereNull('budget_allocations.fiscal_year_id')
                    ->orWhere('budget_allocations.fiscal_year_id', $fiscalYear->id);
            }))
            ->withSum(['transactions as obligations_sum' => fn ($q) => $q->where('type', BudgetTransaction::OBLIGATION)], 'amount')
            ->get(['id', 'pap_id', 'allocated_amount']);

        // Summed per division in PHP; rounding at each step keeps peso
        // amounts at two decimals.
        $totals = [];

        foreach ($lines as $line) {
            $divisionId = $divisionByPap[(int) $line->pap_id] ?? null;

            if ($divisionId === null) {
                continue;
            }

            $totals[$divisionId]['allotment'] = round(($totals[$divisionId]['allotment'] ?? 0) + (float) $line->allocated_amount, 2);
            $totals[$divisionId]['obligations'] = round(($totals[$divisionId]['obligations'] ?? 0) + (float) $line->obligations_sum, 2);
        }

        return $totals;
    }

    /**
     * Overdue documents (Document::OVERDUE_DAYS rule) currently held by
     * each division, its sections or its people.
     *
     * @return array<int, int>
     */
    public function overdueDocumentsByDivision(array $divisionIds): array
    {
        if ($divisionIds === []) {
            return [];
        }

        return Document::query()
            ->overdue()
            ->whereIn('holder_division_id', $divisionIds)
            ->selectRaw('holder_division_id, COUNT(*) AS aggregate')
            ->groupBy('holder_division_id')
            ->pluck('aggregate', 'holder_division_id')
            ->mapWithKeys(fn ($count, $id) => [(int) $id => (int) $count])
            ->all();
    }

    /* ------------------------------------------------------------------
     | Administrator: system console
     * ------------------------------------------------------------------ */

    /**
     * Administrator dashboard figures: user counts (active, inactive,
     * without a role), workflow templates, Google Drive status, overdue
     * documents, failed queue jobs (null when the table does not exist) and
     * the latest activity feed.
     */
    public function systemConsole(): array
    {
        return [
            'users' => [
                'active' => User::query()->where('is_active', true)->count(),
                'inactive' => User::query()->where('is_active', false)->count(),
                'without_role' => User::query()->whereDoesntHave('roles')->count(),
            ],
            'workflows' => [
                'active' => WorkflowTemplate::query()->where('is_active', true)->count(),
                'total' => WorkflowTemplate::query()->count(),
            ],
            'drive' => $this->driveStatus(),
            'documents_overdue' => Document::query()->overdue()->count(),
            'failed_jobs' => Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : null,
            'recent' => $this->recentActivity(10),
        ];
    }

    /**
     * Google Drive connection as stored in google_drive_settings. Tokens are
     * never decrypted here: "connected" means a refresh token is on file.
     */
    public function driveStatus(): array
    {
        // Schema check keeps the console working before the Drive migration has run.
        $setting = Schema::hasTable('google_drive_settings') ? GoogleDriveSetting::current() : null;
        $connected = $setting !== null && filled($setting->getRawOriginal('refresh_token'));

        return [
            'connected' => $connected,
            'email' => $setting?->google_email,
            'root_folder_set' => filled($setting?->root_folder_id),
            'connected_at' => $setting?->connected_at,
            // GoogleDriveService saves the row each time it refreshes the
            // access token, so updated_at is the last refresh.
            'last_refresh' => $connected ? ($setting->updated_at ?? $setting->connected_at) : null,
            'expires_at' => $setting?->expires_at,
        ];
    }

    /**
     * Latest task workflow events and document record changes, newest
     * first.
     *
     * Each source is limited to $limit before merging, so the merged list
     * holds the true latest $limit rows. Trashed tasks and documents keep
     * their label but get no link. Rows also carry the record's title.
     *
     * @return Collection<int, array{at:\Carbon\CarbonInterface|null, user:?string, kind:string, action:string, label:?string, href:?string}>
     */
    public function recentActivity(int $limit = 10): Collection
    {
        $taskRows = TaskActivityLog::query()
            ->with(['user:id,name', 'actingBy:id,name', 'task' => fn ($q) => $q->withTrashed()->select('id', 'title', 'created_at', 'deleted_at')])
            ->latest('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (TaskActivityLog $log) => [
                'at' => $log->created_at,
                // "Admin (acting as person)" for rows written while acting.
                'user' => $log->user ? $log->actorName() : null,
                'kind' => 'Task',
                'action' => $log->action,
                'label' => $log->task ? self::taskControlNo($log->task) : null,
                'title' => $log->task?->title,
                'href' => $log->task && !$log->task->trashed() ? route('tasks.show', $log->task->id) : null,
            ]);

        $documentRows = DocumentAccessLog::query()
            ->with(['user:id,name', 'actingBy:id,name', 'document' => fn ($q) => $q->withTrashed()])
            ->whereIn('action', self::DOCUMENT_CHANGE_ACTIONS)
            ->latest('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (DocumentAccessLog $log) => [
                'at' => $log->created_at,
                // "Admin (acting as person)" for rows written while acting.
                'user' => $log->user ? $log->actorName() : null,
                'kind' => 'Document',
                'action' => $log->actionLabel(),
                'label' => $log->document?->controlNumber(),
                'title' => $log->document?->title,
                'href' => $log->document && !$log->document->trashed() ? route('documents.show', $log->document->id) : null,
            ]);

        return $taskRows->concat($documentRows)
            ->sortByDesc(fn ($row) => $row['at']?->getTimestamp() ?? 0)
            ->take($limit)
            ->values();
    }

    /** $part as a percentage of $whole, one decimal; null when $whole is zero or less. */
    public static function percent(float|int $part, float|int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /* ------------------------------------------------------------------
     | Links (docs/DESIGN-SYSTEM.md "Link contract")
     * ------------------------------------------------------------------ */

    /** Task statuses the task list filters by, as the dashboards name them. */
    public const STATUS_IN_REVIEW = 'For Review';
    public const STATUS_RETURNED = 'For Revision';

    /**
     * /tasks with link-contract filters (search, status, assignee, pap,
     * division, open, overdue). Null, '' and false values are dropped;
     * true becomes 1.
     */
    public static function taskListUrl(array $filters = []): string
    {
        $query = [];

        foreach ($filters as $key => $value) {
            if ($value === null || $value === '' || $value === false) {
                continue;
            }

            $query[$key] = $value === true ? 1 : $value;
        }

        return route('tasks.index', $query);
    }

    /**
     * Whether $viewer may open paps.show for the PAP: the paps.view
     * permission (route middleware) and PapScope::canView. The PAP ids the
     * viewer can see are loaded once per request.
     */
    public function canViewPap(User $viewer, int|string|null $papId): bool
    {
        if (!$papId || !$viewer->can('paps.view')) {
            return false;
        }

        $scope = app(PapScope::class);

        if ($scope->isAdmin($viewer)) {
            return true;
        }

        $ids = $this->requestCache('paps.' . $viewer->id, fn () => $scope->paps($viewer)->pluck('paps.id')->all());

        return isset($ids[(int) $papId]);
    }

    /**
     * Whether $viewer may open activities.show for the activity: the same
     * check as PapActivityPolicy::view (activities.view and
     * PapActivity::visibleTo), with the visible ids loaded once per request.
     */
    public function canViewActivity(User $viewer, int|string|null $activityId): bool
    {
        if (!$activityId || !$viewer->can('activities.view')) {
            return false;
        }

        if (app(PapScope::class)->isAdmin($viewer)) {
            return true;
        }

        $ids = $this->requestCache('activities.' . $viewer->id, fn () => PapActivity::query()
            ->visibleTo($viewer)
            ->pluck('pap_activities.id')
            ->all());

        return isset($ids[(int) $activityId]);
    }

    /**
     * Overdue documents the viewer can open (Document::visibleTo), per
     * logbook. Empty when the viewer lacks documents.view.
     *
     * @return array<string, int> classification => count, in logbook order, zeros left out
     */
    public function overdueDocumentsByClassification(User $viewer): array
    {
        if (!$viewer->can('documents.view')) {
            return [];
        }

        $counts = Document::query()
            ->visibleTo($viewer)
            ->overdue()
            ->selectRaw('classification, COUNT(*) AS aggregate')
            ->groupBy('classification')
            ->pluck('aggregate', 'classification');

        $rows = [];

        foreach (Document::CLASSIFICATIONS as $classification) {
            $count = (int) ($counts[$classification] ?? 0);

            if ($count > 0) {
                $rows[$classification] = $count;
            }
        }

        return $rows;
    }

    /**
     * Per-request memo (request attributes), so a dashboard asks each
     * visibility question once however many rows it renders.
     *
     * @return array<int, true>
     */
    private function requestCache(string $key, \Closure $load): array
    {
        $attributes = request()->attributes;
        $key = 'bro360.dashboard.' . $key;

        if (!$attributes->has($key)) {
            $attributes->set($key, array_fill_keys(array_map('intval', $load()), true));
        }

        return $attributes->get($key);
    }
}
