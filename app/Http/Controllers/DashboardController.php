<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Pap;
use App\Models\PapActivity;
use App\Models\Task;
use App\Models\TaskReview;
use App\Models\User;
use App\Services\DashboardMetrics;
use App\Services\WorkflowProgressService;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Home page (/dashboard) for every signed-in user.
 *
 * One entry point, six variants: the office overview (administrators),
 * sector, division, section (Supervisor), reviewer and personal (Staff)
 * dashboards. User::dashboardVariant() decides which one a user gets.
 * Each variant limits its figures to the viewer's own scope: the whole
 * office, the sector (offices row), the division, the section
 * (organizational_units row), or, on the reviewer and staff dashboards,
 * the viewer's own reviews and tasks. Task figures (summaries, overdue,
 * workload, PAP implementation) cover the active fiscal year; personal
 * review queues, the reviewer's task list, the staff page's upcoming
 * activities and overdue documents are not limited to it.
 *
 * Collaborators: WorkflowProgressService (task scopes, summaries, review
 * queues, workload), DashboardMetrics (document readiness, division
 * comparison, system console, overdue documents) and
 * MyWorkController::workspaceData() for the Staff page. Read-only: no
 * action here writes to the database.
 */
class DashboardController extends Controller
{
    /** Administrator role names. Not read here: User::dashboardVariant() picks the office dashboard. */
    private const ADMIN_ROLES = Roles::ADMIN;

    /** Roles above a section; left out of section and division workload tables. */
    private const HEAD_ROLES = Roles::HEADS;

    /** Readiness rows on the office and sector dashboards; the division one lists all. */
    public const READINESS_LIMIT = 12;

    /** Rows in the division dashboard's In review, Returned and Overdue panels. */
    public const DIVISION_LIST_LIMIT = 8;

    /**
     * Inject the task/review scope service and the dashboard figures service.
     */
    public function __construct(
        private WorkflowProgressService $progress,
        private DashboardMetrics $metrics,
    ) {}

    /**
     * Pick the dashboard for the signed-in user. For users holding several
     * roles the first match wins, in this order: administrator, Sector Head,
     * Division Head, Supervisor, Reviewer (only when not also Staff), Staff.
     * Users with none of these roles get the personal (Staff) dashboard
     * rather than office-wide numbers.
     *
     * Route: GET /dashboard (dashboard), any authenticated user. Returns the
     * view of the chosen variant.
     */
    public function index()
    {
        /** @var User $user */
        $user = Auth::user();
        $user->loadMissing(['roles', 'office', 'division', 'organizationalUnit']);

        // One rule for every place that needs it: User::dashboardVariant().
        return match ($user->dashboardVariant()) {
            Roles::DASHBOARD_OFFICE => $this->officeDashboard($user),
            Roles::DASHBOARD_SECTOR => $this->sectorHeadDashboard($user),
            Roles::DASHBOARD_DIVISION => $this->divisionHeadDashboard($user),
            Roles::DASHBOARD_SUPERVISOR => $this->supervisorDashboard($user),
            Roles::DASHBOARD_REVIEWER => $this->reviewerDashboard($user),
            default => $this->staffDashboard($user),
        };
    }

    /* ==================================================================
     | Administrator: Office Overview (all of BRO, active fiscal year)
     * ================================================================== */

    /**
     * Office overview for administrators: task summary and overdue tasks
     * office-wide, PAP implementation for the active fiscal year, document
     * readiness, upcoming activities and work, overdue documents, and the
     * system console (Drive connection, failed jobs). The context strip
     * points at the most urgent item, Drive first.
     *
     * Returns the "dashboard" view.
     */
    private function officeDashboard(User $user)
    {
        $scope = $this->progress->officeTasks();
        $summary = $this->progress->summary($scope);

        $officePendingReviews = $this->progress->pendingReviews(null, $scope)->count();
        $myPendingReviews = $this->progress->pendingReviews($user->id)->unique('task_id')->values();

        $overdueTasks = $this->progress->overdue($scope)
            ->with(['status', 'pap', 'assignee'])
            ->limit(8)
            ->get();

        $paps = $this->fiscalYearPaps(Pap::query());
        $papImplementation = $this->papRows($paps);
        $overallImplementation = $this->averageProgress($papImplementation);

        $upcomingActivities = $this->upcomingActivities(PapActivity::query()->visibleTo($user));

        $upcomingTasks = $this->progress->dueWithin($scope, 30)
            ->with(['pap', 'status'])
            ->limit(8)
            ->get();

        $taskOverview = $this->metrics->documentReadiness(PapActivity::query()->visibleTo($user), $user, self::READINESS_LIMIT);
        $taskOverviewTotal = $this->metrics->readinessActivityCount(PapActivity::query()->visibleTo($user));

        $console = $this->metrics->systemConsole();
        $overdueDocuments = $this->metrics->overdueDocumentsByClassification($user);

        // The task list is already limited to what the viewer can open, so
        // office-wide figures need no extra filter.
        $taskFilters = [];

        // Drive first: while it is disconnected every upload to task,
        // activity and document folders fails.
        $canManageDrive = $user->can('google-drive.manage');

        $context = $this->context('Bangsamoro Revenue Office', [
            [
                $console['drive']['connected'] ? 0 : 1,
                'Google Drive not connected',
                'Google Drive not connected',
                $canManageDrive ? route('google.drive.connect') : '#system',
                $canManageDrive ? 'Connect Google Drive' : 'Google Drive not connected',
            ],
            [(int) ($console['failed_jobs'] ?? 0), 'failed background job', 'failed background jobs', '#system'],
            [$myPendingReviews->count(), 'review waiting for you', 'reviews waiting for you', route('my-work.reviews')],
            [$summary['overdue'], 'overdue task office-wide', 'overdue tasks office-wide', '#overdue'],
        ]);

        return view('dashboard', compact(
            'context',
            'summary',
            'officePendingReviews',
            'overdueTasks',
            'papImplementation',
            'overallImplementation',
            'upcomingActivities',
            'upcomingTasks',
            'taskOverview',
            'taskOverviewTotal',
            'console',
            'overdueDocuments',
            'taskFilters'
        ));
    }

    /* ==================================================================
     | Sector Head: the user's sector (offices row)
     * ================================================================== */

    /**
     * Sector Head view of their sector (users.office_id): tasks whose PAP
     * belongs to one of the sector's divisions, a per-division comparison,
     * PAP implementation, staff workload (heads left out), readiness and
     * upcoming activities, plus the head's own approvals queue. Without a
     * sector on record the figures cover the whole office.
     *
     * Returns the "dashboards.sector-head" view.
     */
    private function sectorHeadDashboard(User $user)
    {
        $officeId = $user->office_id;
        $scope = $this->progress->sectorTasks($officeId);
        $summary = $this->progress->summary($scope);

        // Approvals queue: steps assigned to this user in the task's active
        // review group, already forwarded to them.
        $myPendingReviews = $this->progress->pendingReviews($user->id)->unique('task_id')->values();

        $divisions = Division::query()
            ->when($officeId, fn($q) => $q->where('office_id', $officeId))
            ->orderBy('name')
            ->get();

        // [0] keeps whereIn() valid and empty when the sector has no divisions.
        $paps = $this->fiscalYearPaps(
            Pap::query()->whereIn('division_id', $divisions->pluck('id')->all() ?: [0])
        );

        $papImplementation = $this->papRows($paps);
        $overallImplementation = $this->averageProgress($papImplementation);

        $divisionComparison = $this->metrics->divisionComparison($divisions, $paps, $papImplementation, $scope);

        // reviews and assignments: what canOpenTask() reads, so a task the
        // Sector Head cannot open (no sector on record) renders as text.
        $overdueTasks = $this->progress->overdue($scope)
            ->with(['status', 'pap.division', 'assignee', 'reviews', 'assignments'])
            ->limit(8)
            ->get();

        $staff = User::with(['roles', 'division'])
            ->when($officeId, fn($q) => $q->where('office_id', $officeId))
            ->whereDoesntHave('roles', fn($q) => $q->whereIn('name', self::HEAD_ROLES))
            ->orderBy('name')
            ->get();



        $staffWorkload = $this->progress->workload($staff, $scope)
            ->sortByDesc(fn($row) => [$row['overdue'], $row['open']])
            ->values();

        $activityQuery = PapActivity::query()
            ->visibleTo($user)
            ->whereHas('pap', fn($q) => $q->whereIn('division_id', $divisions->pluck('id')->all() ?: [0]));
        $taskOverview = $this->metrics->documentReadiness(clone $activityQuery, $user, self::READINESS_LIMIT);
        $taskOverviewTotal = $this->metrics->readinessActivityCount(clone $activityQuery);
        $upcomingActivities = $this->upcomingActivities(clone $activityQuery);

        $sectorName = $user->office?->name ?? 'All sectors';
        $overdueDocuments = $this->metrics->overdueDocumentsByClassification($user);

        // The task list shows a Sector Head their sector's tasks already.
        $taskFilters = [];

        $fiscalYear = $this->progress->activeFiscalYear();

        

        $context = $this->context($sectorName, [
            [$myPendingReviews->count(), 'review waiting for you', 'reviews waiting for you', route('my-work.reviews')],
            [$summary['overdue'], 'overdue task in the sector', 'overdue tasks in the sector', '#overdue'],
        ]);

        return view('dashboards.sector-head', compact(
            'context',
            'summary',
            'myPendingReviews',
            'divisionComparison',
            'overdueTasks',
            'papImplementation',
            'overallImplementation',
            'taskOverview',
            'taskOverviewTotal',
            'upcomingActivities',
            'staffWorkload',
            'sectorName',
            'overdueDocuments',
            'taskFilters'
        ));
    }

    /* ==================================================================
     | Division Head: the user's division
     * ================================================================== */

    /**
     * Division Head view of their division: In review (with the current
     * review stage), Returned (with who returned it) and Overdue panels, the
     * latest division tasks, staff workload grouped by section, PAP
     * implementation, readiness for every activity and the head's own
     * review queue. Task-list links carry ?division= so counts match.
     *
     * Returns the "dashboards.division-chief" view.
     */
    private function divisionHeadDashboard(User $user)
    {
        $divisionId = $user->division_id;
        // General tasks from the division count too (the Division Head can open them).
        $scope = $this->progress->divisionTasks($divisionId, withGeneral: true);
        $summary = $this->progress->summary($scope);

        // The three lists show the first DIVISION_LIST_LIMIT tasks; the panel
        // counts and the "N more" footers use $summary, which counts the
        // same scope.
        $inReviewTasks = $this->progress->inReview($scope)
            ->with(WorkflowProgressService::WORKFLOW_RELATIONS)
            ->orderByRaw('CASE WHEN tasks.due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('tasks.due_date')
            ->limit(self::DIVISION_LIST_LIMIT)
            ->get()
            ->map(fn(Task $task) => ['task' => $task, 'stage' => $this->progress->currentStage($task)]);

        $returnedTasks = $this->progress->returned($scope)
            ->with(['status', 'pap', 'assignee', 'reviews.reviewer'])
            ->orderBy('tasks.due_date')
            ->limit(self::DIVISION_LIST_LIMIT)
            ->get()
            ->map(fn(Task $task) => [
                'task' => $task,
                'returned_by' => $task->reviews->where('status', 'Returned')->sortByDesc('returned_at')->first(),
            ]);

        $overdueTasks = $this->progress->overdue($scope)
            ->with(['status', 'pap', 'assignee'])
            ->limit(self::DIVISION_LIST_LIMIT)
            ->get();

        $myPendingReviews = $this->progress->pendingReviews($user->id)->unique('task_id')->values();

        $paps = $this->fiscalYearPaps(Pap::query()->where('division_id', $divisionId));
        $papImplementation = $this->papRows($paps);
        $overallImplementation = $this->averageProgress($papImplementation);

        $divisionTaskList = (clone $scope)
            ->with(['pap', 'activity', 'status', 'assignee', 'reviews'])
            ->latest()
            ->limit(15)
            ->get();

        $staff = User::with(['roles', 'organizationalUnit'])
            ->where('division_id', $divisionId)
            ->whereDoesntHave('roles', fn($q) => $q->whereIn('name', self::HEAD_ROLES))
            ->orderBy('name')
            ->get();

        $divisionStaff = $this->progress->workload($staff, $scope);
        $staffBySection = $this->metrics->workloadBySection($divisionStaff);

        $activityQuery = PapActivity::query()
            ->visibleTo($user)
            ->whereHas('pap', fn($q) => $q->where('division_id', $divisionId));
        $taskOverview = $this->metrics->documentReadiness(clone $activityQuery, $user);
        $upcomingActivities = $this->upcomingActivities(clone $activityQuery);

        $divisionName = $user->division?->name ?? 'No division assigned';
        $taskFilters = ['division' => $divisionId];

        $context = $this->context($divisionName, [
            [$myPendingReviews->count(), 'review waiting for you', 'reviews waiting for you', route('my-work.reviews')],
            [$summary['returned'], 'task returned for revision', 'tasks returned for revision', '#returned'],
            [$summary['overdue'], 'overdue task in the division', 'overdue tasks in the division', '#overdue'],
        ]);

        return view('dashboards.division-chief', compact(
            'context',
            'summary',
            'inReviewTasks',
            'returnedTasks',
            'overdueTasks',
            'myPendingReviews',
            'papImplementation',
            'overallImplementation',
            'divisionTaskList',
            'divisionStaff',
            'staffBySection',
            'taskOverview',
            'upcomingActivities',
            'divisionName',
            'taskFilters'
        ));
    }

    /* ==================================================================
     | Supervisor: the user's section (organizational_units row)
     * ================================================================== */

    /**
     * Supervisor view of their section: review queues (their own, the rest
     * of the section's, and reviews coming up next), team workload, overdue
     * tasks and open section tasks with their review stage. The section is
     * WorkflowProgressService::sectionScope(); a Supervisor with no section
     * on record falls back to their division.
     *
     * Returns the "dashboards.supervisor" view.
     */
    private function supervisorDashboard(User $user)
    {
        $section = $this->progress->sectionScope($user);
        $scope = $section['query'];
        $members = $section['members'];
        $summary = $this->progress->summary($scope);

        // Review queue: mine first, then the rest of the section.
        $myPendingReviews = $this->progress->pendingReviews($user->id)->unique('task_id')->values();

        $otherMemberIds = $members->pluck('id')->reject(fn($id) => (int) $id === (int) $user->id)->values()->all();

        $sectionPendingReviews = empty($otherMemberIds)
            ? collect()
            : $this->progress->pendingReviews($otherMemberIds);

        $upNextReviews = $this->progress->upNextReviews($user->id)->unique('task_id')->values();

        // The Supervisor stays in their own team table; other heads who
        // happen to sit in the section are left out.
        $team = $members
            ->filter(fn(User $member) => (int) $member->id === (int) $user->id
                || $member->roles->pluck('name')->intersect(self::HEAD_ROLES)->isEmpty())
            ->values();

        $teamWorkload = $this->progress->workload($team, $scope)
            ->sortByDesc(fn($row) => [$row['overdue'], $row['returned'], $row['open']])
            ->values();

        // 'reviews' and 'assignments' are loaded so the view can ask
        // WorkflowProgressService::canOpenTask() without extra queries.
        $overdueTasks = $this->progress->overdue($scope)
            ->with(['status', 'pap', 'assignee', 'reviews', 'assignments'])
            ->get();

        $sectionTasks = (clone $scope)
            ->with([...WorkflowProgressService::WORKFLOW_RELATIONS, 'assignments'])
            ->whereHas('status', fn($q) => $q->whereNotIn('name', WorkflowProgressService::CLOSED_STATUSES))
            ->orderByRaw('CASE WHEN tasks.due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('tasks.due_date')
            ->limit(20)
            ->get()
            ->map(fn(Task $task) => ['task' => $task, 'stage' => $this->progress->currentStage($task)]);

        $sectionName = $section['rule'] === 'section'
            ? ($user->organizationalUnit?->name ?? 'Section')
            : ($user->division?->name ?? 'No division assigned');

        $scopeLabel = $section['rule'] === 'section' && $user->division
            ? $sectionName . ' · ' . $user->division->name
            : $sectionName;

        // Task list links carry the same scope as the figures: the section's
        // members (assignee or co-assignee, as in sectionScope()), or the
        // division when the Supervisor has no section on record. Without
        // this a Supervisor's list also holds tasks they created or review
        // in other sections, and the counts would not match.
        $taskFilters = $section['rule'] === 'division'
            ? ['division' => $user->division_id]
            : ['section' => $user->organizational_unit_id];

        $context = $this->context($scopeLabel, [
            [$myPendingReviews->count(), 'review waiting for you', 'reviews waiting for you', '#review-queue'],
            [$summary['returned'], 'task returned to the section', 'tasks returned to the section', DashboardMetrics::taskListUrl($taskFilters + ['status' => DashboardMetrics::STATUS_RETURNED])],
            [$summary['overdue'], 'overdue task in the section', 'overdue tasks in the section', '#overdue'],
        ]);

        $scopeRule = $section['rule'];

        return view('dashboards.supervisor', compact(
            'context',
            'summary',
            'myPendingReviews',
            'sectionPendingReviews',
            'upNextReviews',
            'teamWorkload',
            'overdueTasks',
            'sectionTasks',
            'sectionName',
            'scopeRule',
            'taskFilters'
        ));
    }

    /* ==================================================================
     | Reviewer (without the Staff role)
     * ================================================================== */

    /**
     * Reviewer view (Reviewer role without Staff): reviews waiting for them
     * and coming up next, their last ten finished reviews, reviews finished
     * this calendar year, open tasks assigned to them and upcoming activities
     * they are focal person for or review tasks in.
     *
     * Returns the "dashboards.reviewer" view.
     */
    private function reviewerDashboard(User $user)
    {
        $myPendingReviews = $this->progress->pendingReviews($user->id)->unique('task_id')->values();
        $upNextReviews = $this->progress->upNextReviews($user->id)->unique('task_id')->values();

        // whereHas('task'): a soft-deleted task keeps its review rows.
        $reviewHistory = TaskReview::with(['task.pap', 'task.status'])
            ->whereHas('task')
            ->where('reviewer_id', $user->id)
            ->whereIn('status', ['Completed', 'Returned'])
            ->latest('updated_at')
            ->limit(10)
            ->get();

        $finishedThisYear = TaskReview::whereHas('task')
            ->where('reviewer_id', $user->id)
            ->whereIn('status', ['Completed', 'Returned'])
            ->whereYear('updated_at', now()->year)
            ->count();

        $myTaskList = $this->progress->tasksAssignedTo($user->id)
            ->with(['pap', 'status'])
            ->whereHas('status', fn($q) => $q->whereNotIn('name', WorkflowProgressService::CLOSED_STATUSES))
            ->orderBy('due_date')
            ->limit(10)
            ->get();

        $upcomingActivities = $this->upcomingActivities(
            PapActivity::query()->visibleTo($user)->where(function ($query) use ($user) {
                $query->where('focal_user_id', $user->id)
                    ->orWhereHas('tasks.reviews', fn($q) => $q->where('reviewer_id', $user->id));
            })
        );

        $unit = $user->organizationalUnit?->name ?? $user->division?->name ?? 'Reviewer';

        $context = $this->context($unit, [
            [$myPendingReviews->count(), 'review waiting for you', 'reviews waiting for you', '#review-queue'],
        ]);

        return view('dashboards.reviewer', compact(
            'context',
            'myPendingReviews',
            'upNextReviews',
            'reviewHistory',
            'finishedThisYear',
            'myTaskList',
            'upcomingActivities'
        ));
    }

    /* ==================================================================
     | Staff (also Staff + Reviewer). The view is owned by the My Work
     | track: every variable below that existed before must keep its name
     | and meaning. Extra variables are additive.
     * ================================================================== */

    /**
     * Personal dashboard for Staff (and users with no dashboard role): the
     * My Work workspace, upcoming activities they are focal person for or
     * assigned to (as assignee or co-assignee), and a count of reviews
     * waiting for them.
     *
     * Returns the "dashboards.staff" view.
     */
    private function staffDashboard(User $user)
    {
        $userId = $user->id;

        // The page is My Work: same data builder as /my-work, so the two
        // pages always agree.
        $mw = MyWorkController::workspaceData($user, request());

        // Upcoming activities relevant to this staff member
        $upcomingActivities = PapActivity::with('pap')
            ->visibleTo($user)
            ->whereNotNull('start_date')
            ->whereDate('end_date', '>=', today())
            ->where(function ($query) use ($userId) {
                $query->where('focal_user_id', $userId)
                    ->orWhereHas('tasks', function ($taskQuery) use ($userId) {
                        $taskQuery->where(function ($assignmentQuery) use ($userId) {
                            $assignmentQuery->where('assigned_to', $userId)
                                ->orWhereHas('assignments', fn($query) => $query->where('user_id', $userId));
                        });
                    });
            })
            ->orderBy('start_date')
            ->limit(10)
            ->get();

        // Staff who also review (Staff + Reviewer) see a one-line pointer to
        // My Work > Waiting for my review; the My list tab holds only their own work.
        $pendingReviewCount = $this->progress->pendingReviews($userId)->unique('task_id')->count();

        return view('dashboards.staff', compact('mw', 'upcomingActivities', 'pendingReviewCount'));
    }

    /* ==================================================================
     | Shared helpers
     * ================================================================== */

    /**
     * Context strip data: "FY 2026 · <scope> · <date>" and the first
     * candidate action with a non-zero count.
     *
     * A candidate's optional fifth element is literal pill text used in
     * place of "<count> <noun>" (for states such as "Connect Google Drive").
     *
     * @param  array<int, array{0:int,1:string,2:string,3:string,4?:string}>  $candidates  [count, singular, plural, href, text?]
     * @return array{fiscal_year: string|null, scope: string, date: \Illuminate\Support\Carbon, action: array{text: string, href: string}|null}
     */
    private function context(string $scope, array $candidates): array
    {
        $action = null;

        foreach ($candidates as $candidate) {
            [$count, $singular, $plural, $href] = $candidate;
            $text = $candidate[4] ?? null;

            if ($count > 0) {
                $action = [
                    'text' => $text ?? ($count . ' ' . ($count === 1 ? $singular : $plural)),
                    'href' => $href,
                ];
                break;
            }
        }

        return [
            'fiscal_year' => $this->progress->fiscalYearLabel(),
            'scope' => $scope,
            'date' => today(),
            'action' => $action,
        ];
    }

    /**
     * PAPs in the active fiscal year (all PAPs when no year is active),
     * ordered by PAP code, with activities and tasks preloaded for progress.
     *
     * @return Collection<int, Pap>
     */
    private function fiscalYearPaps(Builder $query): Collection
    {
        $fiscalYear = $this->progress->activeFiscalYear();

        return $query
            ->when($fiscalYear, fn($q) => $q->where('fiscal_year_id', $fiscalYear->id))
            ->with(array_merge(
                ['division'],
                // Everything PapActivity::progress reads, loaded once for the whole list.
                array_map(fn($relation) => 'activities.tasks.' . $relation, WorkflowProgressService::PROGRESS_RELATIONS),
            ))
            ->orderBy('pap_code')
            ->get();
    }

    /**
     * Rows for the PAP implementation table. A PAP's progress is the
     * average of its activities' progress (0 with no activities), clamped
     * to 0-100.
     *
     * @param  Collection<int, Pap>  $paps
     * @return Collection<int, array{id:int, division_id:int|null, code:string|null, name:string, division:string|null, progress:float|int, activity_count:int}>
     */
    private function papRows(Collection $paps): Collection
    {
        return $paps->map(function (Pap $pap) {
            $progress = $pap->activities->isEmpty()
                ? 0
                : round($pap->activities->avg(fn($activity) => $activity->progress), 1);

            return [
                'id' => $pap->id,
                'division_id' => $pap->division_id,
                'code' => $pap->pap_code,
                'name' => $pap->name,
                'division' => $pap->division?->name,
                'progress' => max(0, min(100, $progress)),
                'activity_count' => $pap->activities->count(),
            ];
        })->values();
    }

    /** Overall implementation: the plain average of the PAP rows' progress, one decimal. */
    private function averageProgress(Collection $rows): float
    {
        return $rows->isEmpty() ? 0.0 : round((float) $rows->avg('progress'), 1);
    }

    /**
     * The next ten activities from $query that have a start date and have
     * not ended yet, limited to the active fiscal year's PAPs when one is
     * active, soonest first. The caller's query sets the visibility scope.
     *
     * @return Collection<int, PapActivity>
     */
    private function upcomingActivities(Builder $query): Collection
    {
        $fiscalYear = $this->progress->activeFiscalYear();

        return $query
            ->with('pap')
            ->whereNotNull('start_date')
            ->whereDate('end_date', '>=', today())
            ->when($fiscalYear, fn($q) => $q->whereHas('pap', fn($p) => $p->where('fiscal_year_id', $fiscalYear->id)))
            ->orderBy('start_date')
            ->limit(10)
            ->get();
    }
}
