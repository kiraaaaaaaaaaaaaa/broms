<?php

namespace App\Http\Controllers;

use App\Models\PapActivity;
use App\Models\User;
use App\Policies\PapActivityPolicy;
use App\Services\DashboardMetrics;
use App\Services\PapScope;
use App\Services\ReportService;
use App\Services\WorkflowProgressService;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * PAP activities, scoped through the parent PAP (see PapActivityPolicy).
 *
 * Activities are the scheduled events under a PAP that tasks hang off.
 * This controller serves the /activities list, the detail page (tasks,
 * document readiness, timeline, linked documents) and the add / edit /
 * delete forms; it writes to pap_activities only. Collaborators: PapScope
 * (hierarchy scope and labels), PapActivityPolicy (view / manage rules,
 * manageablePaps), WorkflowProgressService (task progress and which tasks
 * the viewer may open), DashboardMetrics (document readiness columns) and
 * ReportService (linked documents).
 *
 * Every action authorizes in the controller, so the pages are safe even
 * without `can:` route middleware:
 *   index    activities.view, rows limited by PapActivity::visibleTo;
 *            filters ?search=&pap=&status=&quarter= (link contract)
 *   show     policy view
 *   create   activities.create; the PAP list holds only manageable PAPs
 *   edit     policy update; the PAP cannot change once the activity has tasks
 *   destroy  policy delete; refused while the activity has tasks
 */
class ActivityController extends Controller
{
    /** PapScope resolves the viewer's hierarchy scope; the policy supplies manageablePaps(). */
    public function __construct(
        private PapScope $scope,
        private PapActivityPolicy $policy,
    ) {}

    /** Recorded statuses an activity can be saved with. */
    public const RECORDED_STATUSES = ['Planned', 'Ongoing', 'Completed', 'Cancelled', 'Deferred'];

    /** Task statuses that keep a task "active" (WorkflowProgressService::ACTIVE_STATUSES). */
    private const ACTIVE_TASK_STATUSES = ['Pending', 'In Progress', 'For Review', 'For Revision'];

    /**
     * Activity list. Filters follow the link contract
     * (/activities?search=&pap=&status=&quarter=); status is the monitoring
     * status shown in the list (PapActivity::monitoringStatus), so a filter
     * always matches the pills on screen.
     *
     * GET /activities (activities.index), policy viewAny (activities.view).
     * Returns the activities.index view with a paginated list plus the
     * per-row Edit / PAP-link permissions and the filter options.
     */
    public function index(Request $request)
    {
        $user = $this->user();

        Gate::authorize('viewAny', PapActivity::class);

        $filters = $this->indexFilters($request);

        $query = PapActivity::query()
            ->visibleTo($user)
            ->with([
                'pap',
                'focalPerson',
                'tasks.status',
                'tasks.reviews.workflowStep',
                'tasks.routings.workflowStep',
            ])
            ->withCount('tasks');

        $this->applyIndexFilters($query, $filters);

        $activities = $query
            ->orderByRaw('pap_activities.start_date is null')
            ->orderByDesc('pap_activities.start_date')
            ->orderByDesc('pap_activities.id')
            ->paginate($this->perPage($request))
            ->withQueryString();

        $pagePapIds = $activities->pluck('pap_id')->filter()->unique()->values()->all() ?: [0];

        // One query for the Edit links instead of a policy check per row.
        $editablePapIds = Gate::allows('activities.update')
            ? $this->policy->manageablePaps($user)
                ->whereIn('paps.id', $pagePapIds)
                ->pluck('paps.id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        // PAP codes link up only when the viewer may open that PAP.
        $linkablePapIds = Gate::allows('paps.view')
            ? $this->scope->paps($user)
                ->whereIn('paps.id', $pagePapIds)
                ->pluck('paps.id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $papOptions = $this->scope->paps($user)
            ->orderBy('paps.pap_code')
            ->get(['paps.id', 'paps.pap_code', 'paps.name']);

        // A ?pap= outside the picker (e.g. a focal person's activity under a
        // PAP outside their scope) still filters; name it in the header.
        $selectedPap = $filters['pap']
            ? ($papOptions->firstWhere('id', $filters['pap'])
                ?? PapActivity::query()->visibleTo($user)->where('pap_id', $filters['pap'])->with('pap:id,pap_code,name')->first()?->pap)
            : null;

        return view('activities.index', [
            'activities' => $activities,
            'editablePapIds' => $editablePapIds,
            'linkablePapIds' => $linkablePapIds,
            'canCreate' => Gate::allows('create', PapActivity::class),
            'scopeLabel' => $this->scope->describe($user),
            'filters' => $filters,
            'hasFilters' => $filters['search'] !== '' || $filters['pap'] || $filters['status'] || $filters['quarter'],
            'papOptions' => $papOptions,
            'selectedPap' => $selectedPap,
            'statusOptions' => PapActivity::MONITORING_STATUSES,
        ]);
    }

    /**
     * Add-activity form. GET /activities/create (activities.create), policy
     * create (activities.create). Returns the activities.create view with
     * the manageable PAPs and active users as focal-person options.
     */
    public function create(Request $request)
    {
        Gate::authorize('create', PapActivity::class);

        $user = $this->user();
        $options = $this->formOptions($user);

        // ?pap_id= from a PAP page: preselect it, and send Cancel and the
        // breadcrumb back to that PAP. Only PAPs the user manages count.
        $papId = $request->query('pap_id');
        $contextPap = is_scalar($papId) && ctype_digit((string) $papId)
            ? $options['paps']->firstWhere('id', (int) $papId)
            : null;

        return view('activities.create', $options + [
            'contextPap' => $contextPap,
            'canViewContextPap' => $contextPap !== null && Gate::allows('paps.view'),
        ]);
    }

    /**
     * Save a new activity. POST /activities (activities.store), policy
     * create. The PAP must be one the user manages (validateActivity).
     * Inserts into pap_activities and redirects to the new activity's page.
     */
    public function store(Request $request)
    {
        Gate::authorize('create', PapActivity::class);

        $user = $this->user();

        $validated = $this->validateActivity($request, $user);
        $validated['created_by'] = $user->id;
        $validated['updated_by'] = $user->id;

        $activity = PapActivity::create($validated);

        return redirect()
            ->route('activities.show', $activity)
            ->with('success', "\u{201C}{$activity->title}\u{201D} added.");
    }

    /**
     * Activity detail page. GET /activities/{activity} (activities.show),
     * policy view (activity visible through PapActivity::visibleTo).
     * Read-only; returns the activities.show view with the tasks and their
     * progress, document readiness, timeline, linked documents and the
     * Edit / Delete / Add task permissions.
     */
    public function show(PapActivity $activity, WorkflowProgressService $workflow, ReportService $reports)
    {
        Gate::authorize('view', $activity);

        $user = $this->user();

        $activity->load([
            'pap.division',
            'focalPerson',
            'creator',
            'updater',
            'tasks.pap.division',
            'tasks.assignee',
            'tasks.assignments',
            'tasks.creator',
            'tasks.status',
            'tasks.reviews.reviewer',
            'tasks.reviews.workflowStep',
            'tasks.routings.workflowStep',
        ]);

        $canUpdate = Gate::allows('update', $activity);
        // Route::has() keeps the Delete button hidden if the destroy route is
        // ever removed from routes/web.php.
        $canDelete = Route::has('activities.destroy') && Gate::allows('delete', $activity);

        // Document readiness: the latest task of each readiness type
        // (Concept Note, APF, Memo, PAR), the same rule as the dashboards.
        $typeMap = app(DashboardMetrics::class)->readinessTypeMap();
        $readiness = collect(DashboardMetrics::READINESS_COLUMNS)
            ->map(function (string $label, string $column) use ($activity, $typeMap) {
                $task = $activity->tasks
                    ->filter(fn ($task) => ($typeMap[(int) $task->task_type_id] ?? null) === $column)
                    ->sortByDesc(fn ($task) => sprintf('%012d-%010d', $task->created_at?->getTimestamp() ?? 0, $task->id))
                    ->first();

                return [
                    'label' => $label,
                    'task' => $task,
                    'state' => match (true) {
                        $task === null => 'missing',
                        $task->status?->name === 'Completed' => 'done',
                        default => 'started',
                    },
                ];
            });

        return view('activities.show', [
            'readiness' => $readiness,
            'timeline' => $this->activityTimeline($activity),
            'activity' => $activity,
            'canUpdate' => $canUpdate,
            'canDelete' => $canDelete,
            'canViewPap' => $this->canViewPap($activity),
            'canCreateTask' => $activity->pap !== null && Gate::allows('tasks.create'),
            'monitoringStatus' => $activity->monitoringStatus(),
            'deleteBlocker' => $canDelete ? $this->deleteBlocker($activity) : null,
            // Only link tasks the viewer can open; others are listed without a link.
            'openableTaskIds' => $activity->tasks
                ->filter(fn ($task) => $workflow->canOpenTask($user, $task))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all(),
            // Same progress definition as the task list and task page.
            'taskProgress' => $activity->tasks
                ->mapWithKeys(fn ($task) => [(int) $task->id => $workflow->progressDetail($task)])
                ->all(),
            'linkedDocuments' => $reports->linkedDocuments($user, null, $activity->tasks->pluck('id')->all(), limit: null),
        ]);
    }

    /**
     * Timeline tab: the activity record and its tasks (created, completed),
     * newest first, from what show() already loaded.
     *
     * @return Collection<int, array{at: Carbon, who: ?string, action: string, detail: ?string}>
     */
    private function activityTimeline(PapActivity $activity)
    {
        $entries = collect([[
            'at' => $activity->created_at,
            'who' => $activity->creator?->name,
            'action' => 'Activity added',
            'detail' => $activity->pap?->pap_code,
        ]]);

        if ($activity->updated_at && $activity->created_at && $activity->updated_at->gt($activity->created_at)) {
            $entries->push([
                'at' => $activity->updated_at,
                'who' => $activity->updater?->name,
                'action' => 'Activity details last changed',
                'detail' => 'Recorded status: '.$activity->status,
            ]);
        }

        foreach ($activity->tasks as $task) {
            $entries->push([
                'at' => $task->created_at,
                'who' => $task->creator?->name,
                'action' => 'Task created',
                'detail' => $task->controlNumber().' · '.$task->title,
            ]);

            if ($task->completed_at) {
                $entries->push([
                    'at' => $task->completed_at,
                    'who' => null,
                    'action' => 'Task completed',
                    'detail' => $task->controlNumber().' · '.$task->title,
                ]);
            }
        }

        return $entries
            ->filter(fn ($entry) => $entry['at'] !== null)
            ->sortByDesc(fn ($entry) => $entry['at']->getTimestamp())
            ->values();
    }

    /**
     * Edit-activity form. GET /activities/{activity}/edit (activities.edit),
     * policy update (the user manages the activity's PAP). Returns the
     * activities.edit view.
     */
    public function edit(PapActivity $activity)
    {
        Gate::authorize('update', $activity);

        $activity->load('pap');

        return view('activities.edit', array_merge($this->formOptions($this->user(), $activity), [
            'activity' => $activity,
            'canViewPap' => $this->canViewPap($activity),
        ]));
    }

    /**
     * Save activity changes. PUT /activities/{activity} (activities.update),
     * policy update. Moving the activity to another PAP is refused while it
     * has tasks (papChangeBlocker). Updates pap_activities and redirects to
     * the activity page.
     *
     * @throws ValidationException when the PAP change is blocked
     */
    public function update(Request $request, PapActivity $activity)
    {
        Gate::authorize('update', $activity);

        $user = $this->user();

        $validated = $this->validateActivity($request, $user);

        if ($blocker = $this->papChangeBlocker($activity, (int) $validated['pap_id'])) {
            throw ValidationException::withMessages(['pap_id' => $blocker]);
        }

        $validated['updated_by'] = $user->id;

        $activity->update($validated);

        return redirect()
            ->route('activities.show', $activity)
            ->with('success', 'Activity updated.');
    }

    /**
     * Soft delete. Refused while the activity has tasks: deleting it would
     * drop those tasks' activity from task pages, the calendar and the
     * Activity Monitoring report, and hide their review history from the
     * activity view. Cancel or defer the activity instead.
     *
     * DELETE /activities/{activity} (activities.destroy), policy delete.
     * Redirects to the activity page with an error when blocked, otherwise
     * to the activity list.
     */
    public function destroy(PapActivity $activity)
    {
        Gate::authorize('delete', $activity);

        if ($blocker = $this->deleteBlocker($activity)) {
            return redirect()
                ->route('activities.show', $activity)
                ->with('error', $blocker);
        }

        $user = $this->user();
        $title = $activity->title;
        $papCode = $activity->pap?->pap_code;

        // updated_by records who deleted it; it and the soft delete commit
        // together or not at all.
        DB::transaction(function () use ($activity, $user) {
            $activity->forceFill(['updated_by' => $user->id])->save();
            $activity->delete();
        });

        return redirect()
            ->route('activities.index')
            ->with('success', "\u{201C}{$title}\u{201D}".($papCode ? " ({$papCode})" : '')
                .' deleted. It no longer appears in activity lists, the calendar or reports; an administrator can restore it from the database if needed.');
    }

    /* ------------------------------------------------------------------
     | Index filters
     * ------------------------------------------------------------------ */

    /**
     * ?search= (title, location, description, PAP code or name), ?pap= (PAP
     * id), ?status= (monitoring status, case-insensitive), ?quarter= (1-4).
     * Anything malformed is dropped, never trusted.
     *
     * @return array{search: string, pap: ?int, status: ?string, quarter: ?int}
     */
    private function indexFilters(Request $request): array
    {
        $search = $request->query('search');
        $search = is_string($search) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $search)), 0, 100) : '';

        $pap = $request->query('pap');
        $pap = is_scalar($pap) && ctype_digit((string) $pap) && (int) $pap > 0 ? (int) $pap : null;

        $status = $request->query('status');
        $status = is_string($status)
            ? collect(PapActivity::MONITORING_STATUSES)->first(fn ($s) => strcasecmp($s, trim($status)) === 0)
            : null;

        $quarter = $request->query('quarter');
        $quarter = is_scalar($quarter) ? (int) ltrim((string) $quarter, 'Qq') : 0;

        return [
            'search' => $search,
            'pap' => $pap,
            'status' => $status,
            'quarter' => $quarter >= 1 && $quarter <= 4 ? $quarter : null,
        ];
    }

    /**
     * Apply the parsed filters to the list query.
     *
     * @param  Builder<PapActivity>  $query
     * @param  array{search: string, pap: ?int, status: ?string, quarter: ?int}  $filters  from indexFilters()
     */
    private function applyIndexFilters(Builder $query, array $filters): void
    {
        $table = 'pap_activities';

        if ($filters['search'] !== '') {
            $search = $filters['search'];

            $query->where(function (Builder $q) use ($search, $table) {
                Like::whereAny($q, ["{$table}.title", "{$table}.location", "{$table}.description"], $search);

                $q->orWhereHas('pap', fn (Builder $pap) => Like::whereAny($pap, ['paps.pap_code', 'paps.name'], $search));
            });
        }

        if ($filters['pap']) {
            $query->where($table.'.pap_id', $filters['pap']);
        }

        if ($filters['quarter']) {
            // Accepts the quarter stored as "2" or as "Q2".
            $query->whereIn($table.'.quarter', [(string) $filters['quarter'], 'Q'.$filters['quarter']]);
        }

        if ($filters['status']) {
            $this->whereMonitoringStatus($query, $filters['status']);
        }
    }

    /**
     * SQL form of PapActivity::monitoringStatus(), so the status filter can
     * paginate. Same rules, in the same order:
     *   Cancelled / Deferred  as recorded
     *   Completed  recorded Completed, or every countable task Completed and
     *              the end date passed (or no end date)
     *   Delayed    end date passed (not all done), or an active task is past due
     *   Upcoming   start date after today
     *   Ongoing    the rest
     * ActivityFilterTest checks this against monitoringStatus().
     */
    private function whereMonitoringStatus(Builder $query, string $status): void
    {
        $table = 'pap_activities';
        $today = today()->toDateString();
        $activeStatuses = self::ACTIVE_TASK_STATUSES;

        $countable = fn (Builder $t) => $t->whereDoesntHave('status', fn (Builder $s) => $s->where('name', 'Cancelled'));
        $notDone = fn (Builder $t) => $t->whereDoesntHave('status', fn (Builder $s) => $s->whereIn('name', ['Completed', 'Cancelled']));
        $overdueTask = fn (Builder $t) => $t->whereNotNull('tasks.due_date')
            ->whereDate('tasks.due_date', '<', $today)
            ->whereHas('status', fn (Builder $s) => $s->whereIn('name', $activeStatuses));

        $allDone = fn (Builder $q) => $q->whereHas('tasks', $countable)->whereDoesntHave('tasks', $notDone);
        $notAllDone = fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereDoesntHave('tasks', $countable)->orWhereHas('tasks', $notDone));
        $endPassed = fn (Builder $q) => $q->whereNotNull($table.'.end_date')->whereDate($table.'.end_date', '<', $today);
        $endNotPassed = fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNull($table.'.end_date')->orWhereDate($table.'.end_date', '>=', $today));
        $live = fn (Builder $q) => $q->whereNotIn($table.'.status', ['Cancelled', 'Deferred', 'Completed']);
        // Not "all tasks done with no end date" (that reads as Completed).
        $notDoneOpenEnded = fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNotNull($table.'.end_date')->orWhere($notAllDone));

        match ($status) {
            'Cancelled', 'Deferred' => $query->where($table.'.status', $status),

            'Completed' => $query->where(fn (Builder $q) => $q
                ->where($table.'.status', 'Completed')
                ->orWhere(fn (Builder $derived) => $derived
                    ->whereNotIn($table.'.status', ['Cancelled', 'Deferred'])
                    ->where($allDone)
                    ->where(fn (Builder $end) => $end->whereNull($table.'.end_date')->orWhereDate($table.'.end_date', '<', $today)))),

            'Delayed' => $query->where($live)->where(fn (Builder $q) => $q
                ->where(fn (Builder $late) => $late->where($endPassed)->where($notAllDone))
                ->orWhereHas('tasks', $overdueTask)),

            'Upcoming' => $query->where($live)
                ->whereNotNull($table.'.start_date')
                ->whereDate($table.'.start_date', '>', $today)
                ->where($endNotPassed)
                ->whereDoesntHave('tasks', $overdueTask)
                ->where($notDoneOpenEnded),

            default => $query->where($live) // Ongoing
                ->where($endNotPassed)
                ->whereDoesntHave('tasks', $overdueTask)
                ->where(fn (Builder $q) => $q->whereNull($table.'.start_date')->orWhereDate($table.'.start_date', '<=', $today))
                ->where($notDoneOpenEnded),
        };
    }

    /* ------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    /**
     * Upward link to the PAP: only when the viewer may open it (paps.view and
     * PapScope). A focal person outside the PAP's scope sees the code only.
     */
    private function canViewPap(PapActivity $activity): bool
    {
        return $activity->pap !== null
            && Gate::allows('paps.view')
            && $this->scope->canView($this->user(), $activity->pap);
    }

    /**
     * Why the activity cannot move to another PAP, or null when it can.
     * Its tasks carry the PAP too (tasks.pap_id), and they count toward that
     * PAP's accomplishment and reports; moving only the activity would split
     * them across two PAPs.
     */
    private function papChangeBlocker(PapActivity $activity, int $papId): ?string
    {
        if ($papId === (int) $activity->pap_id) {
            return null;
        }

        $taskCount = $activity->tasks()->count();

        if ($taskCount === 0) {
            return null;
        }

        $papCode = $activity->pap?->pap_code ?? 'its current PAP';

        return "This activity has {$taskCount} ".str('task')->plural($taskCount)
            ." under {$papCode}, so it has to stay under that PAP. "
            .'To run it under another PAP, create a new activity there and move or recreate the tasks.';
    }

    /** Why the activity cannot be deleted, or null when it can. */
    private function deleteBlocker(PapActivity $activity): ?string
    {
        $taskCount = $activity->relationLoaded('tasks')
            ? $activity->tasks->count()
            : $activity->tasks()->count();

        if ($taskCount === 0) {
            return null;
        }

        return "This activity cannot be deleted: it has {$taskCount} ".str('task')->plural($taskCount)
            .'. Deleting it would hide their review history and drop them from the Activity Monitoring report. '
            .'Set the status to Cancelled or Deferred instead, or move the tasks to another activity first.';
    }

    /**
     * Validate the add / edit form. The PAP must be one the user manages
     * (PapActivityPolicy::manageablePaps), so a forged pap_id outside the
     * user's scope is rejected; the status must be a recorded status.
     *
     * @return array<string, mixed> attributes ready for PapActivity::create() / update()
     */
    private function validateActivity(Request $request, User $user): array
    {
        $papIds = $this->policy->manageablePaps($user)
            ->pluck('paps.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $request->validate([
            'pap_id' => ['required', 'integer', Rule::in($papIds)],
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'location' => 'nullable|string|max:255',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'quarter' => 'nullable|in:1,2,3,4',
            'status' => ['required', Rule::in(self::RECORDED_STATUSES)],
            'focal_user_id' => 'nullable|exists:users,id',
        ], [
            'pap_id.in' => $this->scope->isAdmin($user)
                ? 'Choose a PAP from the list.'
                : 'Choose a PAP of '.$this->papScopeLabel($user).'.',
            'end_date.after_or_equal' => 'The end date cannot be earlier than the start date.',
        ]);
    }

    /**
     * Picker options for the add / edit form: the manageable PAPs, a scope
     * hint, and active users as focal persons. When editing, the current
     * focal person stays listed even if since deactivated, so saving the
     * form does not silently change it.
     *
     * @return array{papScopeHint: ?string, scopeLabel: string, paps: \Illuminate\Database\Eloquent\Collection<int, \App\Models\Pap>, users: \Illuminate\Database\Eloquent\Collection<int, User>}
     */
    private function formOptions(User $user, ?PapActivity $activity = null): array
    {
        $scopeLabel = $this->papScopeLabel($user);

        return [
            // Admins see every PAP, so they get no "only PAPs of..." hint.
            'papScopeHint' => $this->scope->isAdmin($user)
                ? null
                : 'Only PAPs of '.$scopeLabel.' are listed.',
            'scopeLabel' => $scopeLabel,
            'paps' => $this->policy->manageablePaps($user)
                ->orderBy('paps.pap_code')
                ->get(['paps.id', 'paps.pap_code', 'paps.name']),
            'users' => User::query()
                ->where(fn ($q) => $q->where('is_active', true)
                    ->when($activity?->focal_user_id, fn ($w) => $w->orWhere('id', $activity->focal_user_id)))
                ->orderBy('name')
                ->get(['id', 'name']),
        ];
    }

    /**
     * Where the PAP picker draws from, in plain words. Mirrors
     * PapActivityPolicy::manageablePaps(): admins any PAP, Sector Heads
     * their sector, everyone else their own division (Supervisors with a
     * section: that section).
     */
    private function papScopeLabel(User $user): string
    {
        $user->loadMissing(['office', 'division']);

        return match ($this->scope->level($user)) {
            'all', 'section' => $this->scope->describe($user),
            'sector' => ($user->office?->name ?? 'your sector').' (sector)',
            default => ($user->division?->name ?? 'your division').' (division)',
        };
    }

    /** The signed-in user (every route here is behind the auth middleware). */
    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
