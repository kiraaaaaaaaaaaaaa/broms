<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\Document;
use App\Models\GoogleDriveSetting;
use App\Models\Pap;
use App\Models\PapActivity;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskAssignment;
use App\Models\TaskAttachment;
use App\Models\TaskReview;
use App\Models\TaskRouting;
use App\Models\TaskRoutingLog;
use App\Models\TaskStatus;
use App\Models\TaskType;
use App\Models\User;
use App\Models\WorkflowTemplate;
use App\Notifications\TaskAssigned;
use App\Notifications\TaskReassigned;
use App\Notifications\TaskReturnedToAssignee;
use App\Notifications\TaskSubmittedForReview;
use App\Services\GoogleDriveService;
use App\Services\PapScope;
use App\Services\ReportService;
use App\Services\TaskWorkflowCatalog;
use App\Services\WorkflowProgressService;
use App\Support\Like;
use App\Support\Roles;
use App\View\Presenters\TaskHistoryTimeline;
use App\View\Presenters\TaskReviewSteps;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use App\Models\WorkflowTemplateAssignee;

/**
 * Tasks: the unit of work in BROMS, filed under a PAP (optionally one of
 * its activities) or as a General task with no PAP.
 *
 * Covers the whole task lifecycle: the All Tasks list (with the admin-only
 * deleted list), the My Work tabs "Tasks assigned to me" and "Tasks waiting
 * for my review", create / edit / delete / restore, the task detail page,
 * comments, Google Drive attachments, the review workflow (forwarding a
 * workflow group, reviewer actions, returns and resubmission, external
 * routings to divisions / offices), reassignment, and the liaison QR page
 * used to record external routing receipts.
 *
 * Used by every signed-in role; each action checks its own rule here
 * (routes only require auth): tasks.create / tasks.delete permissions,
 * creator / assignee / reviewer membership, Roles::ADMIN for overrides and
 * permanent delete, and PapScope for which PAPs a user may see or file under.
 *
 * Key collaborators: WorkflowProgressService (who may open a task, active
 * workflow group, completion rules, overdue / open definitions),
 * TaskWorkflowCatalog (which review workflow a task type uses),
 * GoogleDriveService (attachment and proof storage), PapScope, and the
 * TaskHistoryTimeline / TaskReviewSteps presenters for the detail page.
 */
class TaskController extends Controller
{
    /**
     * Roles with full administrative access to every task.
     */
    private const ADMIN_ROLES = Roles::ADMIN;

    /**
     * Roles that may reassign a task (and only as its creator or primary
     * assignee). Used by show() for the form and by reassign().
     */
    private const REASSIGN_ROLES = [...Roles::HEADS, Roles::SUPERVISOR];

    /** All tasks › PAP filter value for General tasks (no PAP): ?pap=general */
    public const GENERAL_FILTER = 'general';

    /**
     * Statuses a liaison may set on an external routing through the QR page.
     */
    private const LIAISON_ROUTING_STATUSES = [
        'Received',
        'Completed',
        'Returned',
        'For Revision',
        'On Hold',
    ];

    /**
     * Determine whether the given user holds an administrator role.
     */
    private function userIsAdmin(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->roles()
            ->whereIn('name', self::ADMIN_ROLES)
            ->exists();
    }

    /**
     * Determine whether the authenticated user may view the given task.
     *
     * One rule for the whole app: WorkflowProgressService::canOpenTask
     * (creator, primary or co-assignee, any reviewer, admins, Sector Heads,
     * Division Heads in their division, Supervisors for their section).
     * The task list uses WorkflowProgressService::openableTasks, a subset
     * of this rule, so no row links to a 403.
     */
    private function canAccessTask(Task $task): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user !== null && $this->workflow()->canOpenTask($user, $task);
    }

    /**
     * The shared workflow rules service (task visibility, active group,
     * completion), resolved from the container.
     */
    private function workflow(): WorkflowProgressService
    {
        return app(WorkflowProgressService::class);
    }

    /**
     * Build a safe Content-Disposition header value (UTF-8 filename with
     * an ASCII fallback). Path separators are replaced in both names, and
     * the fallback also has non-ASCII characters, '%' and quotes replaced,
     * because HeaderUtils::makeDisposition() throws on separators, '%' and
     * non-ASCII in the fallback (which would turn a download or preview
     * into a 500).
     */
    private function contentDisposition(string $disposition, ?string $filename): string
    {
        $filename = ($filename !== null && $filename !== '')
            ? str_replace(['/', '\\'], '-', $filename)
            : 'download';

        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? '';
        $fallback = str_replace(['%', '"', '/', '\\'], '_', $fallback);

        if ($fallback === '') {
            $fallback = 'download';
        }

        return HeaderUtils::makeDisposition($disposition, $filename, $fallback);
    }

    /**
     * All Tasks list (GET /tasks, tasks.index).
     *
     * Any signed-in user; rows are limited to the tasks the viewer may open
     * (WorkflowProgressService::openableTasks). Supports the link-contract
     * filters (search, status, assignee, pap, division, open, overdue), filter
     * chips, rows-per-page and the "open" / "overdue" header counts.
     * Administrators can switch to ?show=deleted to list soft-deleted tasks
     * for restore or permanent delete. Read-only; returns the tasks.index view.
     */
    public function index(Request $request)
    {
        // Administrators can open ?show=deleted to list soft-deleted tasks,
        // so they can restore one or delete it permanently (Drive cleanup).
        $canManageDeleted = $this->userIsAdmin(Auth::user());
        $showingDeleted = $canManageDeleted && $request->query('show') === 'deleted';
        $deletedCount = $canManageDeleted ? Task::onlyTrashed()->count() : 0;

        $relations = [
            'pap',
            'assignee',
            'creator',
            ...WorkflowProgressService::PROGRESS_RELATIONS,
        ];

        if ($showingDeleted) {
            // Who deleted it: the latest "Task Deleted" activity entry.
            $relations['activityLogs'] = fn($query) => $query
                ->where('action', 'Task Deleted')
                ->latest('created_at')
                ->with(['user:id,name', 'actingBy:id,name']);
        }

        /** @var User $user */
        $user = Auth::user();

        $statuses = TaskStatus::orderBy('id')->pluck('name');

        // Filters from the link contract:
        // /tasks?search=&status=&assignee=&pap=&division=&open=1&overdue=1
        $filters = $this->taskListFilters($request, $statuses, $showingDeleted);

        // Rows are limited to tasks the viewer can open (deleted tasks are an
        // admin-only list, so they need no scoping).
        $query = $showingDeleted
            ? Task::onlyTrashed()
            : $this->workflow()->openableTasks($user);

        $query->with($relations);
        $this->applyTaskListFilters($query, $filters);

        if ($showingDeleted) {
            $query->latest('deleted_at');
        } elseif (! empty($filters['overdue'])) {
            // Most overdue first, the same order as the dashboards.
            $query->orderBy('tasks.due_date')->latest('tasks.created_at');
        } else {
            $query->latest('tasks.created_at');
        }

        // Rows per page: 5 / 10 / 50 (Controller::PER_PAGE_OPTIONS).
        $tasks = $query->paginate($this->perPage($request))->withQueryString();

        // Same rule destroy() enforces, so the Delete button never leads to a 403.
        $canDelete = fn(Task $task): bool => ! $showingDeleted && $this->canDeleteTask($task);

        // PAP codes link only when the viewer may open the PAP page.
        $viewablePapIds = $this->viewablePapIds($user, $tasks->getCollection()->pluck('pap_id'));

        // Options come from the tasks this viewer can open, so a filter never
        // reveals people, PAPs or divisions outside their scope.
        $filterOptions = $showingDeleted
            ? ['assignees' => collect(), 'paps' => collect(), 'divisions' => collect()]
            : $this->taskListFilterOptions($user, $filters);

        $activeFilters = $this->taskListChips($filters, $filterOptions, $showingDeleted, $request);

        // Quick counts under the page header (link-contract URLs).
        $headerCounts = $showingDeleted ? null : [
            'open' => (clone $this->workflow()->openableTasks($user))
                ->whereHas('status', fn($q) => $q->whereNotIn('name', WorkflowProgressService::CLOSED_STATUSES))
                ->count(),
            'overdue' => $this->workflow()->overdue($this->workflow()->openableTasks($user))->count(),
        ];

        return view('tasks.index', compact(
            'tasks',
            'statuses',
            'showingDeleted',
            'deletedCount',
            'canManageDeleted',
            'canDelete',
            'filters',
            'filterOptions',
            'activeFilters',
            'viewablePapIds',
            'headerCounts'
        ));
    }

    /**
     * Read the task list filters from the query string. Unknown or malformed
     * values (arrays, non-numeric ids, unknown statuses) are ignored.
     *
     * pap is a PAP id, or 'general' for General tasks (no PAP).
     *
     * @return array{search:?string, status:?string, assignee:?int, pap:int|string|null, division:?int, open:bool, overdue:bool}
     */
    private function taskListFilters(Request $request, Collection $statuses, bool $showingDeleted): array
    {
        // Text filter: collapse whitespace, cap at 100 characters, and treat
        // empty or non-string (array) values as absent.
        $string = function (string $key) use ($request): ?string {
            $value = $request->query($key);

            if (! is_string($value)) {
                return null;
            }

            $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

            return $value === '' ? null : mb_substr($value, 0, 100);
        };

        // Id filter: only a positive whole number is accepted.
        $id = function (string $key) use ($request): ?int {
            $value = $request->query($key);

            return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
        };

        $status = $string('status');

        $filters = [
            'search' => $string('search'),
            'status' => $status !== null && $statuses->contains($status) ? $status : null,
            'assignee' => null,
            'pap' => null,
            'division' => null,
            'open' => false,
            'overdue' => false,
        ];

        // The deleted list only searches by title / number and status.
        if (! $showingDeleted) {
            $filters['assignee'] = $id('assignee');
            $filters['pap'] = $request->query('pap') === self::GENERAL_FILTER ? self::GENERAL_FILTER : $id('pap');
            $filters['division'] = $id('division');
            $filters['open'] = $request->query('open') === '1';
            $filters['overdue'] = $request->query('overdue') === '1';
        }

        return $filters;
    }

    /**
     * Apply the task list filters. Open and overdue use the
     * WorkflowProgressService definitions, so the list agrees with every
     * dashboard figure that links to it.
     */
    private function applyTaskListFilters(Builder $query, array $filters): void
    {
        if ($filters['status'] !== null) {
            $query->whereHas('status', fn($q) => $q->where('name', $filters['status']));
        }

        if ($filters['search'] !== null) {
            $search = $filters['search'];

            $query->where(function ($q) use ($search) {
                Like::whereAny($q, ['tasks.title', 'tasks.task_code'], $search);

                $q->orWhereHas('pap', fn($p) => Like::whereAny($p, ['paps.pap_code'], $search));

                // Accept the printed control number in any configured
                // format (Settings > Numbering), "#12" or a bare id.
                if ($ids = Task::idsMatchingCode($search)) {
                    $q->orWhereIn('tasks.id', $ids);
                }

                if (preg_match('/^#?(\d+)$/', $search, $m)) {
                    $q->orWhere('tasks.id', (int) $m[1]);
                }
            });
        }

        if ($filters['assignee'] !== null) {
            // Primary assignee or co-assignee, as in tasksAssignedTo().
            $assignee = $filters['assignee'];

            $query->where(function ($q) use ($assignee) {
                $q->where('tasks.assigned_to', $assignee)
                    ->orWhereHas('assignments', fn($a) => $a->where('user_id', $assignee));
            });
        }

        if ($filters['pap'] === self::GENERAL_FILTER) {
            $query->whereNull('tasks.pap_id');
        } elseif ($filters['pap'] !== null) {
            $query->where('tasks.pap_id', $filters['pap']);
        }

        if ($filters['division'] !== null) {
            // A task's division is its PAP's division; a General task (no
            // PAP) belongs to its creator's division. The list is already
            // limited to tasks the viewer can open.
            $division = (int) $filters['division'];

            $query->where(function ($q) use ($division) {
                $q->whereHas('pap', fn($p) => $p->where('division_id', $division))
                    ->orWhere(fn($general) => $this->workflow()->whereGeneralFromDivision($general, $division));
            });
        }

        if ($filters['open']) {
            $query->whereHas('status', fn($q) => $q->whereNotIn('name', WorkflowProgressService::CLOSED_STATUSES));
        }

        if ($filters['overdue']) {
            $query->whereNotNull('tasks.due_date')
                ->whereDate('tasks.due_date', '<', today())
                ->whereHas('status', fn($q) => $q->whereIn('name', WorkflowProgressService::ACTIVE_STATUSES));
        }
    }

    /**
     * Options for the assignee, PAP and division filters, taken from the
     * tasks the viewer can open. A selected value outside that list is kept
     * so its chip still has a readable label.
     */
    private function taskListFilterOptions(User $user, array $filters): array
    {
        $scope = fn() => $this->workflow()->openableTasks($user);

        $assignees = User::query()
            ->whereIn('id', $scope()->whereNotNull('tasks.assigned_to')->select('tasks.assigned_to'))
            ->when($filters['assignee'], fn($q, $id) => $q->orWhere('id', $id))
            ->orderBy('name')
            ->get(['id', 'name']);

        $paps = Pap::query()
            ->whereIn('id', $scope()->whereNotNull('tasks.pap_id')->select('tasks.pap_id'))
            ->when(is_int($filters['pap']), fn($q) => $q->orWhere('id', $filters['pap']))
            ->orderBy('pap_code')
            ->get(['id', 'pap_code', 'name', 'division_id']);

        // General tasks belong to their creator's division (see the filter).
        $generalDivisionIds = User::query()
            ->whereIn('id', $scope()->whereNull('tasks.pap_id')->select('tasks.created_by'))
            ->whereNotNull('division_id')
            ->distinct()
            ->pluck('division_id');

        $divisionIds = $paps->pluck('division_id')->merge($generalDivisionIds)->filter()->unique()->values();

        $divisions = Division::query()
            ->where(function ($q) use ($divisionIds, $filters) {
                $q->whereIn('id', $divisionIds->all() ?: [0]);

                if ($filters['division']) {
                    $q->orWhere('id', $filters['division']);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name']);

        return compact('assignees', 'paps', 'divisions');
    }

    /**
     * One removable chip per active filter: label plus the list URL without
     * that filter.
     *
     * @return array<int, array{label:string, remove:string}>
     */
    private function taskListChips(array $filters, array $options, bool $showingDeleted, Request $request): array
    {
        $params = array_filter([
            'show' => $showingDeleted ? 'deleted' : null,
            'search' => $filters['search'],
            'status' => $filters['status'],
            'assignee' => $filters['assignee'],
            'pap' => $filters['pap'],
            'division' => $filters['division'],
            'open' => $filters['open'] ? 1 : null,
            'overdue' => $filters['overdue'] ? 1 : null,
        ], fn($value) => $value !== null);

        // Removing a filter keeps the chosen rows per page.
        $keep = $request->has('per_page') ? ['per_page' => $this->perPage($request)] : [];

        $labels = [
            'search' => fn($v) => 'Search: “' . $v . '”',
            'status' => fn($v) => 'Status: ' . $v,
            'assignee' => fn($v) => 'Assignee: ' . ($options['assignees']->firstWhere('id', $v)?->name ?? 'Unknown person'),
            'pap' => fn($v) => $v === self::GENERAL_FILTER
                ? 'General tasks (no PAP)'
                : 'PAP: ' . ($options['paps']->firstWhere('id', $v)?->controlNumber() ?? 'Unknown PAP'),
            'division' => fn($v) => 'Division: ' . ($options['divisions']->firstWhere('id', $v)?->name ?? 'Unknown division'),
            'open' => fn() => 'Open only',
            'overdue' => fn() => 'Overdue only',
        ];

        $chips = [];

        foreach ($labels as $key => $label) {
            if (! array_key_exists($key, $params)) {
                continue;
            }

            $chips[] = [
                'label' => $label($params[$key]),
                'remove' => route('tasks.index', Arr::except($params, [$key]) + $keep),
            ];
        }

        return $chips;
    }

    /**
     * Ids (from $papIds) of the PAPs the user may open (paps.view and
     * PapScope), so a PAP code is only a link when it leads somewhere.
     *
     * @return array<int, int>
     */
    private function viewablePapIds(User $user, Collection $papIds): array
    {
        $papIds = $papIds->filter()->map(fn($id) => (int) $id)->unique()->values();

        if ($papIds->isEmpty() || ! $user->can('paps.view')) {
            return [];
        }

        return app(PapScope::class)->paps($user)
            ->whereIn('paps.id', $papIds->all())
            ->pluck('paps.id')
            ->map(fn($id) => (int) $id)
            ->all();
    }

    /* ------------------------------------------------------------------
     | Origin (?from=) for breadcrumbs and Back
     * ------------------------------------------------------------------ */

    /**
     * Resolve a whitelisted ?from= origin into breadcrumbs and a Back link:
     * pap:{id} | activity:{id} | my-tasks (My Work > Assigned to me) |
     * action-center (My Work > Waiting for my review) | calendar |
     * report:{type}. Anything else, or a record the viewer cannot open,
     * resolves to null, so a crumb never links to a 403.
     *
     * @return array{key:string, crumbs:array<int, array{0:string, 1:?string}>, back:array{label:string, url:string}}|null
     */
    private function resolveOrigin(mixed $from, User $user): ?array
    {
        if (! is_string($from) || $from === '' || strlen($from) > 60) {
            return null;
        }

        if (preg_match('/^pap:(\d{1,10})$/', $from, $m)) {
            $pap = Pap::find((int) $m[1]);

            if (! $this->canOpenPap($user, $pap)) {
                return null;
            }

            return [
                'key' => $from,
                'crumbs' => [['PAPs', route('paps.index')], [$pap->controlNumber(), route('paps.show', $pap)]],
                'back' => ['label' => $pap->controlNumber(), 'url' => route('paps.show', $pap)],
            ];
        }

        if (preg_match('/^activity:(\d{1,10})$/', $from, $m)) {
            $activity = PapActivity::with('pap')->find((int) $m[1]);

            if (! $activity || ! $user->can('view', $activity)) {
                return null;
            }

            return [
                'key' => $from,
                'crumbs' => $this->activityCrumbs($user, $activity),
                'back' => ['label' => $activity->title, 'url' => route('activities.show', $activity)],
            ];
        }

        if (preg_match('/^report:([a-z-]{1,40})$/', $from, $m)) {
            $type = $m[1];
            $meta = ReportService::TYPES[$type] ?? null;

            if (! $meta || ! $user->can('reports.view')) {
                return null;
            }

            $label = $meta['short'] ?? $meta['title'];

            return [
                'key' => $from,
                'crumbs' => [['Reports', route('reports.index')], [$label, route('reports.generate', $type)]],
                'back' => ['label' => $label, 'url' => route('reports.generate', $type)],
            ];
        }

        // The ?from= keys keep their old names (my-tasks, action-center) so
        // saved links still resolve; the lists are now My Work tabs.
        $lists = [
            'my-tasks' => [self::MY_WORK_TASKS_LABEL, route('my-work.tasks'), true],
            'action-center' => [self::MY_WORK_REVIEWS_LABEL, route('my-work.reviews'), true],
            'calendar' => ['Calendar', route('calendar.index'), false],
        ];

        if (isset($lists[$from])) {
            [$label, $url, $inMyWork] = $lists[$from];

            return [
                'key' => $from,
                'crumbs' => $inMyWork
                    ? [['My Work', route('my-work.index')], [$label, $url]]
                    : [[$label, $url]],
                'back' => ['label' => $label, 'url' => $url],
            ];
        }

        return null;
    }

    /** Whether the user may open paps.show for the PAP (route + PapScope). */
    private function canOpenPap(User $user, ?Pap $pap): bool
    {
        return $pap !== null
            && $user->can('paps.view')
            && app(PapScope::class)->canView($user, $pap);
    }

    /**
     * PAPs › PAP › Activity, linking each level only when the viewer may
     * open it. Without paps.view the trail starts at Activities.
     *
     * @return array<int, array{0:string, 1:?string}>
     */
    private function activityCrumbs(User $user, PapActivity $activity): array
    {
        $crumbs = [];
        $pap = $activity->pap;

        if ($user->can('paps.view')) {
            $crumbs[] = ['PAPs', route('paps.index')];

            if ($pap) {
                $crumbs[] = [
                    $pap->controlNumber(),
                    $this->canOpenPap($user, $pap) ? route('paps.show', $pap) : null,
                ];
            }
        } else {
            $crumbs[] = ['Activities', route('activities.index')];
        }

        $crumbs[] = [$activity->title, route('activities.show', $activity)];

        return $crumbs;
    }

    /**
     * Breadcrumbs above the task when no ?from= is given: the record's own
     * hierarchy (PAPs › PAP › Activity), else the viewer's task list.
     *
     * @return array<int, array{0:string, 1:?string}>
     */
    private function taskHierarchyCrumbs(User $user, Task $task, array $parent): array
    {
        $activity = $task->activity;

        if ($activity && $user->can('view', $activity)) {
            $activity->setRelation('pap', $task->pap);

            return $this->activityCrumbs($user, $activity);
        }

        if ($this->canOpenPap($user, $task->pap)) {
            return [['PAPs', route('paps.index')], [$task->pap->controlNumber(), route('paps.show', $task->pap)]];
        }

        return [[$parent['label'], $parent['url']]];
    }

    /**
     * Display the task creation form.
     *
     * Step 1 "What kind of task?": General (no PAP) or PAP-based. PAPs are
     * limited to the ones the user can see (PapScope). Every active task
     * type is listed; its review workflow is previewed on the form, and a
     * type without one lets the user choose an existing workflow (or build
     * a custom one) and, with permission, keep it for the type.
     *
     * GET /tasks/create (tasks.create), requires the tasks.create
     * permission. Accepts ?pap_id=, ?activity_id=, ?kind=, ?task_type_id=,
     * ?workflow_template_id= and ?from= to preselect values; each is
     * ignored unless it matches an option the user may pick. Read-only;
     * returns the tasks.create view.
     */
    public function create(Request $request, TaskWorkflowCatalog $catalog)
    {
        /** @var User $user */
        $user = Auth::user();

        abort_unless($user->can('tasks.create'), 403, 'Your role cannot create tasks.');

        $paps = $this->creatablePaps($user)
            ->with(['activities' => fn($q) => $q->orderBy('title')])
            ->orderBy('name')
            ->get();

        // The people pickers search active accounts as you type
        // (lookup.users); they only need the people chosen before a failed save.
        $users = User::whereIn('id', $this->chosenUserIds($request->old('assigned_users'), $request->old('primary_assignee_id')))
            ->orderBy('name')
            ->get();

        $taskTypes = TaskType::with('workflowTemplate.steps.assignees')
            ->where('is_active', true)
            ->orderBy('title')
            ->get();

        // Numeric query parameter, or null when absent or malformed.
        $idParam = function (string $key) use ($request): ?int {
            $value = $request->query($key);

            return is_string($value) && ctype_digit($value) ? (int) $value : null;
        };

        $selectedPapId = $idParam('pap_id');
        $selectedActivityId = $idParam('activity_id');

        // An activity implies its PAP.
        if ($selectedActivityId) {
            $selectedActivity = $paps->flatMap->activities->firstWhere('id', $selectedActivityId);

            if ($selectedActivity) {
                $selectedPapId = (int) $selectedActivity->pap_id;
            } else {
                $selectedActivityId = null;
            }
        }

        // Only a PAP from the list can be preselected.
        if ($selectedPapId && ! $paps->contains('id', $selectedPapId)) {
            $selectedPapId = null;
        }

        // Back from building a custom workflow: ?task_type_id=&workflow_template_id=
        $selectedTaskTypeId = $idParam('task_type_id');
        $selectedTaskTypeId = $selectedTaskTypeId && $taskTypes->contains('id', $selectedTaskTypeId) ? $selectedTaskTypeId : null;

        $kindParam = $request->query('kind');
        $selectedKind = in_array($kindParam, Task::KINDS, true)
            ? $kindParam
            : ($selectedPapId || $paps->isNotEmpty() ? Task::KIND_PAP : Task::KIND_GENERAL);

        // Workflows a type without its own can use, and every preview the
        // form may show (embedded, so choosing a type needs no request).
        $choosable = $catalog->choosable();
        $typeWorkflowIds = $taskTypes->mapWithKeys(fn(TaskType $type) => [
            $type->id => $catalog->usableWorkflow($type)?->id,
        ])->all();
        $typeWorkflows = $taskTypes->map(fn(TaskType $type) => $catalog->usableWorkflow($type))->filter();
        $previews = $catalog->previews($choosable->concat($typeWorkflows));

        $selectedWorkflowId = $idParam('workflow_template_id');
        $selectedWorkflowId = $selectedWorkflowId && $choosable->contains('id', $selectedWorkflowId) ? $selectedWorkflowId : null;

        // Origin: ?from=, else the PAP or activity the form was opened for.
        $origin = $this->resolveOrigin($request->query('from'), $user)
            ?? ($selectedActivityId ? $this->resolveOrigin('activity:' . $selectedActivityId, $user) : null)
            ?? ($selectedPapId ? $this->resolveOrigin('pap:' . $selectedPapId, $user) : null);

        $breadcrumbs = array_merge(
            $origin['crumbs'] ?? [['Tasks', route('tasks.index')]],
            [['New task']]
        );

        $back = $origin['back'] ?? ['label' => 'Tasks', 'url' => route('tasks.index')];

        return view('tasks.create', [
            'paps' => $paps,
            'users' => $users,
            'workflowTemplates' => $choosable,
            'workflowPreviews' => $previews,
            'typeWorkflowIds' => $typeWorkflowIds,
            'selectedPapId' => $selectedPapId,
            'selectedActivityId' => $selectedActivityId,
            'selectedKind' => $selectedKind,
            'selectedTaskTypeId' => $selectedTaskTypeId,
            'selectedWorkflowId' => $selectedWorkflowId,
            'taskTypes' => $taskTypes,
            'canTagTaskTypes' => TaskWorkflowCatalog::canEditTaskTypes($user),
            'canBuildWorkflows' => TaskWorkflowCatalog::canBuildWorkflows($user),
            'breadcrumbs' => $breadcrumbs,
            'back' => $back,
            'from' => $origin['key'] ?? null,
        ]);
    }

    /**
     * PAPs a new task may be filed under: the ones the user can see
     * (PapScope), the same list the PAP pages and lookups use.
     */
    private function creatablePaps(User $user): Builder
    {
        return app(PapScope::class)->paps($user);
    }

    /**
     * Drive year folder for a General task: the active fiscal year
     * ("FY 2026"), else the year the task was created.
     */
    private function generalTaskYearLabel(Task $task): string
    {
        $year = $this->workflow()->activeFiscalYear()?->year
            ?? $task->created_at?->year
            ?? now()->year;

        return 'FY ' . $year;
    }

    /**
     * JSON: every workflow a task can use (active Task templates with
     * stages), with its ordered stages and reviewers. The task form's
     * "Refresh the list" button calls it after a custom workflow was built
     * in another tab.
     *
     * GET /tasks/workflow-options (tasks.workflow-options), tasks.create
     * permission required. Read-only.
     */
    public function workflowOptions(Request $request, TaskWorkflowCatalog $catalog)
    {
        abort_unless($request->user()?->can('tasks.create'), 403);

        return response()->json([
            'workflows' => array_values($catalog->previews($catalog->choosable())),
        ]);
    }

    /**
     * JSON: the review workflow a task type would use, as ordered stages
     * with reviewer names / roles; "workflow": null when the type has no
     * usable workflow. For people who create tasks or manage task types.
     *
     * GET /task-types/{taskType}/workflow-preview
     * (task-types.workflow-preview). Read-only.
     */
    public function taskTypeWorkflowPreview(Request $request, TaskType $taskType, TaskWorkflowCatalog $catalog)
    {
        $user = $request->user();
        $canManage = TaskWorkflowCatalog::canEditTaskTypes($user);

        abort_unless($user?->can('tasks.create') || $canManage, 403);
        // Inactive types are only shown to people who manage them.
        abort_unless($taskType->is_active || $canManage, 404);

        $taskType->load('workflowTemplate.steps.assignees');
        $workflow = $catalog->usableWorkflow($taskType);

        return response()->json([
            'task_type' => ['id' => $taskType->id, 'title' => $taskType->title],
            'workflow' => $workflow ? $catalog->preview($workflow) : null,
        ]);
    }

    /** Breadcrumb / Back labels for the My Work task tabs (formerly My Tasks and Action Center). */
    public const MY_WORK_TASKS_LABEL = 'Tasks assigned to me';

    public const MY_WORK_REVIEWS_LABEL = 'Tasks waiting for my review';

    /**
     * My Work > Assigned to me (formerly My Tasks; /my-work/tasks, old
     * /my-tasks redirects here): tasks assigned to the signed-in user
     * (primary or co-assignee), filtered by the URL:
     *   ?view=open (default) | due-today | due-week | overdue | completed | all
     *   ?status=<task status> (narrows any view; the status chips use view=all)
     */
    public const MY_TASK_VIEWS = [
        'open' => 'Open',
        'due-today' => 'Due today',
        'due-week' => 'Due in 7 days',
        'overdue' => 'Overdue',
        'completed' => 'Completed',
        'all' => 'All',
    ];

    /**
     * My Work > Tasks assigned to me (GET /my-work/tasks, my-work.tasks).
     *
     * Lists only the signed-in user's own tasks (primary or co-assignee,
     * WorkflowProgressService::tasksAssignedTo), filtered by ?view= and
     * ?status= (see MY_TASK_VIEWS), with per-view and per-status counts for
     * the tabs and chips. Read-only; returns the tasks.mytasks view.
     */
    public function myTasks(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();
        $workflow = $this->workflow();

        $view = $request->query('view');
        $view = is_string($view) && array_key_exists($view, self::MY_TASK_VIEWS) ? $view : 'open';

        $status = $request->query('status');
        $status = is_string($status) && in_array($status, WorkflowProgressService::STATUSES, true) ? $status : null;

        $base = fn() => $workflow->tasksAssignedTo((int) $user->id);

        // Query for one view tab. Due-in-7-days and overdue reuse the
        // WorkflowProgressService definitions so counts match the dashboard;
        // reorder() drops their built-in due-date ordering so the list's own
        // sort below applies.
        $scopeFor = function (string $view) use ($base, $workflow) {
            return match ($view) {
                'open' => $base()->whereHas('status', fn($q) => $q->whereNotIn('name', WorkflowProgressService::CLOSED_STATUSES)),
                'due-today' => $base()
                    ->whereDate('tasks.due_date', today())
                    ->whereHas('status', fn($q) => $q->whereIn('name', WorkflowProgressService::ACTIVE_STATUSES)),
                'due-week' => $workflow->dueWithin($base(), 7)->reorder(),
                'overdue' => $workflow->overdue($base())->reorder(),
                'completed' => $base()->whereHas('status', fn($q) => $q->where('name', 'Completed')),
                default => $base(),
            };
        };

        $viewCounts = collect(self::MY_TASK_VIEWS)
            ->map(fn($label, $key) => $scopeFor($key)->count())
            ->all();

        $statusCounts = $base()
            ->join('task_statuses', 'task_statuses.id', '=', 'tasks.status_id')
            ->selectRaw('task_statuses.name as status_name, count(*) as aggregate')
            ->groupBy('task_statuses.name')
            ->pluck('aggregate', 'status_name')
            ->map(fn($count) => (int) $count)
            ->all();

        $query = $scopeFor($view)
            ->with([
                'pap',
                'activity',
                'assignee',
                'reviews.reviewer',
                ...WorkflowProgressService::PROGRESS_RELATIONS,
            ])
            ->when($status, fn($q, $name) => $q->whereHas('status', fn($s) => $s->where('name', $name)));

        if (in_array($view, ['completed', 'all'], true)) {
            $query->latest('tasks.updated_at');
        } else {
            // Soonest due first; tasks without a due date last.
            $query->orderByRaw('CASE WHEN tasks.due_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('tasks.due_date')
                ->latest('tasks.created_at');
        }

        $tasks = $query->paginate($this->perPage($request))->withQueryString();

        $viewablePapIds = $this->viewablePapIds($user, $tasks->getCollection()->pluck('pap_id'));

        return view('tasks.mytasks', [
            'tasks' => $tasks,
            'view' => $view,
            'status' => $status,
            'views' => self::MY_TASK_VIEWS,
            'viewCounts' => $viewCounts,
            'statuses' => WorkflowProgressService::STATUSES,
            'statusCounts' => $statusCounts,
            'viewablePapIds' => $viewablePapIds,
            'dueThisWeek' => $viewCounts['due-week'],
        ]);
    }

    /**
     * Validation rules for where a task belongs (store and update):
     * kind general|pap (missing = pap, as older forms post), the PAP for a
     * PAP-based task, and an optional activity.
     *
     * @return array<string, array<int, mixed>>
     */
    private function placementRules(Request $request): array
    {
        $kind = $request->input('kind');
        $isPap = ! in_array($kind, Task::KINDS, true) || $kind === Task::KIND_PAP;

        return [
            'kind' => ['nullable', Rule::in(Task::KINDS)],
            // A General task ignores whatever PAP / activity a stale form sends.
            'pap_id' => [Rule::excludeIf(! $isPap), Rule::requiredIf($isPap), 'nullable', 'integer'],
            'pap_activity_id' => [Rule::excludeIf(! $isPap), 'nullable', 'integer', 'exists:pap_activities,id'],
        ];
    }

    /**
     * Custom validation messages shared by store() and update() for the
     * placement and assignee fields.
     *
     * @return array<string, string>
     */
    private function placementMessages(): array
    {
        return [
            'kind.in' => 'Choose General task or PAP-based task.',
            'pap_id.required' => 'Choose the PAP this task is for, or choose General task.',
            'assigned_users.*.exists' => 'One of the chosen people has no active account. Remove them and choose someone else.',
        ];
    }

    /**
     * Who can be assigned: active accounts (the same people lookup.users
     * offers), plus on edit the people already on the task.
     */
    private function assignableUserRule(?Task $task = null): Exists
    {
        $current = $task
            ? $task->assignments()->pluck('user_id')->push($task->assigned_to)->filter()->map(fn($id) => (int) $id)->all()
            : [];

        return Rule::exists('users', 'id')->where(fn($query) => $query
            ->where('is_active', true)
            ->when($current !== [], fn($q) => $q->orWhereIn('id', $current)));
    }

    /**
     * Where the task goes, after validation: a General task has no PAP or
     * activity (anything sent is cleared); a PAP-based task needs a PAP the
     * user can see (PapScope; on edit the task's current PAP is kept even
     * if it is outside that scope) and an activity of that PAP.
     *
     * @return array{kind:string, pap_id:?int, pap_activity_id:?int}
     */
    private function resolvePlacement(array $validated, User $user, ?Task $current = null): array
    {
        $kind = $validated['kind'] ?? Task::KIND_PAP;

        if ($kind === Task::KIND_GENERAL) {
            return ['kind' => Task::KIND_GENERAL, 'pap_id' => null, 'pap_activity_id' => null];
        }

        $papId = (int) $validated['pap_id'];
        $keepsCurrent = $current && $current->pap_id !== null && (int) $current->pap_id === $papId;

        if (! $keepsCurrent && ! $this->creatablePaps($user)->whereKey($papId)->exists()) {
            throw ValidationException::withMessages([
                'pap_id' => 'Choose a PAP from the list. You can only add tasks to PAPs you can see.',
            ]);
        }

        $activityId = ! empty($validated['pap_activity_id']) ? (int) $validated['pap_activity_id'] : null;

        // Make sure the selected activity belongs to the selected PAP.
        if ($activityId) {
            $activityBelongsToPap = DB::table('pap_activities')
                ->where('id', $activityId)
                ->where('pap_id', $papId)
                ->exists();

            if (! $activityBelongsToPap) {
                throw ValidationException::withMessages([
                    'pap_activity_id' => 'The selected activity does not belong to the selected PAP.',
                ]);
            }
        }

        return ['kind' => Task::KIND_PAP, 'pap_id' => $papId, 'pap_activity_id' => $activityId];
    }

    /**
     * Store a new task and generate its reviewer sequence.
     *
     * POST /tasks (tasks.store), tasks.create permission required. Resolves
     * the review workflow (the task type's own, else the one chosen on the
     * form, optionally saved onto the type by people who may edit task
     * types), then in one transaction writes the task (status Pending, a QR
     * review token and its control number), task_assignments, one
     * task_reviews row per internal reviewer and one task_routings row per
     * external division / office destination, numbered by workflow group
     * (review_order), plus a "Created" activity log. TaskAssigned
     * notifications go to every assignee after commit. Redirects to the new
     * task page, keeping the ?from= origin.
     *
     * @throws ValidationException when the PAP, activity or workflow cannot
     *                             be used, or a workflow step resolves to no reviewers
     */
    public function store(Request $request, TaskWorkflowCatalog $catalog)
    {
        /** @var User|null $user */
        $user = Auth::user();



        abort_unless($user?->can('tasks.create'), 403, 'Your role cannot create tasks.');

        // Where the form was opened from, so the new task page keeps the
        // same breadcrumb and Back link (resolved again, so a tampered
        // value is simply dropped).
        $origin = $this->resolveOrigin($request->input('from'), $user);

        $validated = $request->validate(array_merge($this->placementRules($request), [
            'description' => [
                'nullable',
                'string',
            ],

            'priority' => [
                'required',
                Rule::in(['Low', 'Normal', 'High', 'Urgent']),
            ],

            'assigned_users' => [
                'required',
                'array',
                'min:1',
            ],

            'assigned_users.*' => [
                'required',
                'integer',
                'distinct',
                $this->assignableUserRule(),
            ],

            'primary_assignee_id' => [
                'required',
                'integer',
                Rule::in($request->input('assigned_users', [])),
            ],

            'start_date' => [
                'nullable',
                'date',
            ],

            'due_date' => [
                'nullable',
                'date',
                'after_or_equal:start_date',
            ],

            'task_type_id' => [
                'required',
                'integer',
                Rule::exists('task_types', 'id')
                    ->where('is_active', true),
            ],

            // Only used when the task type has no workflow of its own.
            'workflow_template_id' => [
                'nullable',
                'integer',
            ],

            'save_workflow_for_type' => [
                'nullable',
                'boolean',
            ],

            'task_name' => [
                'nullable',
                'string'
            ],

        ]), $this->placementMessages());



        $placement = $this->resolvePlacement($validated, $user);

        $taskType = TaskType::with('workflowTemplate.steps')
            ->where('is_active', true)
            ->findOrFail($validated['task_type_id']);

        // The type's own workflow when it has a usable one; otherwise the
        // workflow chosen on the form (any active Task workflow with stages).
        $workflowTemplate = $catalog->usableWorkflow($taskType);
        $saveForType = false;

        if (! $workflowTemplate) {
            $chosenId = $validated['workflow_template_id'] ?? null;
            $workflowTemplate = $chosenId
                ? $catalog->choosable()->firstWhere('id', (int) $chosenId)
                : null;

            if (! $workflowTemplate) {
                throw ValidationException::withMessages([
                    'workflow_template_id' => $chosenId
                        ? 'The chosen review workflow cannot be used. Choose an active workflow from the list.'
                        : $taskType->title . ' has no review workflow yet. Choose one from the list.',
                ]);
            }

            // Tag the type only for people who may edit task types.
            $saveForType = $request->boolean('save_workflow_for_type')
                && TaskWorkflowCatalog::canEditTaskTypes($user);
        }

        // Automatically determine the task title and workflow.
        $validated['title'] = $taskType->title;
        $validated['workflow_template_id'] = $workflowTemplate->id;

        // Retrieve the Pending task status.
        $pendingStatus = TaskStatus::where('name', 'Pending')->first();

        if (! $pendingStatus) {
            throw ValidationException::withMessages([
                'workflow_template_id' => 'The Pending task status is not configured.',
            ]);
        }

        // Load the selected workflow and its ordered reviewer groups.
        $workflow = WorkflowTemplate::with([
            'steps' => function ($query) {
                $query->orderBy('step_order')
                    ->with([
                        'assignees' => function ($assigneeQuery) {
                            $assigneeQuery->orderBy('review_order');
                        },
                    ]);
            },
        ])->findOrFail($validated['workflow_template_id']);

        if ($workflow->steps->isEmpty()) {
            throw ValidationException::withMessages([
                'workflow_template_id' => 'The selected workflow has no configured steps.',
            ]);
        }

        return DB::transaction(function () use (
            $validated,
            $pendingStatus,
            $workflow,
            $taskType,
            $origin,
            $placement,
            $saveForType
        ) {
            // Create the task (General tasks have no PAP or activity).
            $task = Task::create([
                'kind' => $placement['kind'],
                'pap_id' => $placement['pap_id'],
                'pap_activity_id' => $placement['pap_activity_id'],
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'assigned_to' => $validated['primary_assignee_id'],
                'created_by' => Auth::id(),
                'status_id' => $pendingStatus->id,
                'priority' => $validated['priority'],
                'start_date' => $validated['start_date'] ?? null,
                'due_date' => $validated['due_date'] ?? null,
                'qr_review_token' => bin2hex(random_bytes(32)),
                'task_type_id' => $taskType->id,
                'task_name' => $validated['task_name'] ?? null,
                'workflow_template_id' => $validated['workflow_template_id'],
            ]);

            // Control number from Settings > Numbering (IdGenerator).
            $task->assignCode();

            // Send notifications to all assigned users after the task is committed.
            DB::afterCommit(function () use ($validated, $task) {

                $assignerName = Auth::user()?->name ?? config('bro360.brand.short');

                $assignedUsers = User::whereIn(
                    'id',
                    $validated['assigned_users']
                )->get();

                foreach ($assignedUsers as $assignedUser) {
                    $assignedUser->notify(
                        new TaskAssigned($task, $assignerName)
                    );
                }
            });

            // Create task assignments.
            foreach ($validated['assigned_users'] as $userId) {
                TaskAssignment::create([
                    'task_id' => $task->id,
                    'user_id' => $userId,
                    'assignment_role' => (int) $userId === (int) $validated['primary_assignee_id']
                        ? 'Primary'
                        : 'Assignee',
                    'assigned_by' => Auth::id(),
                ]);
            }

            $globalReviewOrder = 0;
            $workflowGroupsCreated = 0;
            $internalReviewGroupsCreated = 0;
            $externalRoutingGroupsCreated = 0;

            $seenReviewers = [];

            // Process workflow steps in their configured order.
            foreach ($workflow->steps as $step) {

                // Group assignment targets by configured review order.
                $reviewerGroups = $step->assignees->groupBy('review_order');

                // Support legacy direct assignments: older workflow steps
                // stored a single target on the step itself
                // (assignment_type / assignment_id, or just role_id) instead
                // of workflow step assignee rows.
                if ($reviewerGroups->isEmpty()) {

                    if ($step->assignment_type && $step->assignment_id) {

                        $reviewerGroups = collect([
                            1 => collect([
                                (object) [
                                    'assignment_type' => $step->assignment_type,
                                    'assignment_id' => $step->assignment_id,
                                ],
                            ]),
                        ]);
                    } elseif ($step->role_id) {

                        $reviewerGroups = collect([
                            1 => collect([
                                (object) [
                                    'assignment_type' => 'role',
                                    'assignment_id' => $step->role_id,
                                ],
                            ]),
                        ]);
                    }
                }

                if ($reviewerGroups->isEmpty() && $step->is_required) {
                    throw ValidationException::withMessages([
                        'workflow_template_id' => "No assignments are configured for {$step->step_name}.",
                    ]);
                }

                // Process each assignment group.
                foreach ($reviewerGroups as $groupAssignments) {

                    $groupReviewers = collect();
                    $externalDestinations = collect();

                    foreach ($groupAssignments as $assignment) {

                        $assignmentType = $assignment->assignment_type;
                        $assignmentId = (int) $assignment->assignment_id;

                        /*
             * EXTERNAL ROUTING
             * Division and Office do not require individual users.
             */
                        if (in_array($assignmentType, ['division', 'office', 'organizational_unit'], true)) {

                            $destinationTable = match ($assignmentType) {
                                'division' => 'divisions',
                                'office' => 'offices',
                                'organizational_unit' => 'organizational_units',
                            };

                            $destinationExists = DB::table($destinationTable)
                                ->where('id', $assignmentId)
                                ->exists();

                            if (! $destinationExists) {
                                throw ValidationException::withMessages([
                                    'workflow_template_id' => "The selected {$assignmentType} destination ID {$assignmentId} does not exist.",
                                ]);
                            }

                            $externalDestinations->push([
                                'type' => $assignmentType,
                                'id' => $assignmentId,
                            ]);

                            continue;
                        }

                        /*
             * INTERNAL REVIEW
             * Every other assignment type resolves to individual users
             * (resolveReviewers), who each get their own review row.
             */
                        $resolvedUsers = $this->resolveReviewers(
                            $assignmentType,
                            $assignmentId
                        );

                        if ($resolvedUsers->isEmpty()) {
                            throw ValidationException::withMessages([
                                'workflow_template_id' => "No users were found for {$assignmentType} assignment ID {$assignmentId} in {$step->step_name}.",
                            ]);
                        }

                        $groupReviewers = $groupReviewers->merge($resolvedUsers);
                    }

                    // Remove duplicate internal reviewers: a person reviews a
                    // task once, in the first group that names them, even if
                    // a later group's role or unit includes them again.
                    $groupReviewers = $groupReviewers
                        ->unique('id')
                        ->reject(function ($reviewer) use (&$seenReviewers) {
                            return isset($seenReviewers[$reviewer->id]);
                        })
                        ->values();

                    // Remove duplicate external destinations within this group.
                    $externalDestinations = $externalDestinations
                        ->unique(function ($destination) {
                            return $destination['type'] . '-' . $destination['id'];
                        })
                        ->values();

                    // Skip only if this group has neither internal nor external targets.
                    if (
                        $groupReviewers->isEmpty() &&
                        $externalDestinations->isEmpty()
                    ) {
                        continue;
                    }

                    $globalReviewOrder++;

                    // Every group starts Pending; a group becomes actionable
                    // only when an assignee forwards it (submitForReview).
                    $groupStatus = 'Pending';

                    /*
         * CREATE INTERNAL REVIEW RECORDS
         */
                    foreach ($groupReviewers as $reviewer) {

                        TaskReview::create([
                            'task_id' => $task->id,
                            'reviewer_id' => $reviewer->id,
                            'workflow_step_id' => $step->id,
                            'review_order' => $globalReviewOrder,
                            'status' => $groupStatus,
                            'received_at' => null,
                        ]);

                        $seenReviewers[$reviewer->id] = true;
                    }

                    if ($groupReviewers->isNotEmpty()) {
                        $internalReviewGroupsCreated++;
                    }

                    /*
         * CREATE EXTERNAL ROUTING RECORDS
         */
                    foreach ($externalDestinations as $destination) {

                        TaskRouting::create([
                            'task_id' => $task->id,
                            'workflow_step_id' => $step->id,
                            'destination_type' => $destination['type'],
                            'destination_id' => $destination['id'],
                            'review_order' => $globalReviewOrder,
                            'status' => 'Pending',
                            'qr_token' => bin2hex(random_bytes(32)),
                        ]);

                        $externalRoutingGroupsCreated++;
                    }

                    $workflowGroupsCreated++;
                }
            }

            if ($workflowGroupsCreated === 0) {
                throw ValidationException::withMessages([
                    'workflow_template_id' => 'The selected workflow did not produce any valid internal or external assignments.',
                ]);
            }

            // Record task creation.
            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'Created',
                'details' => [
                    'workflow_template_id' => $workflow->id,
                    'workflow_name' => $workflow->name,
                    'workflow_groups_created' => $workflowGroupsCreated,
                    'internal_review_groups_created' => $internalReviewGroupsCreated,
                    'external_routing_groups_created' => $externalRoutingGroupsCreated,
                ],
            ]);

            // "Use this workflow for all future … tasks" (checked in store()
            // against the task-type permission).
            $message = $task->controlNumber() . ' created with the ' . $workflow->name . ' workflow.';

            if ($saveForType) {
                $taskType->update(['workflow_template_id' => $workflow->id]);
                $message .= ' Future ' . $taskType->title . ' tasks will use it too.';
            }

            return redirect()
                ->route('tasks.show', array_filter([
                    'task' => $task->id,
                    'from' => $origin['key'] ?? null,
                ]))
                ->with('success', $message);
        });
    }

    /**
     * Task detail page (GET /tasks/{task}, tasks.show).
     *
     * Anyone who may open the task (WorkflowProgressService::canOpenTask).
     * Builds everything the tabbed page needs: header facts and due-date
     * signal, breadcrumbs / Back (from ?from= or the PAP › activity
     * hierarchy), the active workflow group and whether the viewer may
     * forward it, the viewer's own actionable review, the review steps and
     * merged history timeline, linked documents the viewer may open, the
     * Edit modal data (creator only) and the Reassign candidates (active
     * people in the assignee's division / office, built only when the
     * viewer holds a REASSIGN_ROLES role and is the creator or primary
     * assignee). Read-only;
     * returns the tasks.show view.
     */
    public function show(Request $request, Task $task)
    {
        abort_unless(
            $this->canAccessTask($task),
            403,
            'You are not authorized to view this task.'
        );

        /** @var User $viewer */
        $viewer = Auth::user();
        $userId = Auth::id();

        // The Edit dialog has no workflow chooser, so it only offers types
        // with a usable workflow, plus the task's own type (which keeps the
        // workflow the task was created with). update() applies the same rule.
        $catalog = app(TaskWorkflowCatalog::class);
        $taskTypes = TaskType::with('workflowTemplate.steps')
            ->where('is_active', true)
            ->orderBy('title')
            ->get()
            ->filter(fn(TaskType $type) => (int) $type->id === (int) $task->task_type_id || $catalog->usableWorkflow($type))
            ->values();

        // Load task information and related records.
        $task->load([
            'pap.fiscalYear',
            'pap.division',
            'pap.fundSource',
            'activity',
            'assignee',
            'creator',
            'status',
            'assignments.user',
            'reviews.reviewer',
            'reviews.workflowStep',
            'comments.user',
            'comments.actingBy:id,name',
            'attachments.uploader',
            'activityLogs.user',
            'activityLogs.actingBy:id,name',
            'routings.workflowStep',
            'routings.dispatcher',
            'routings.actionBy',
            'routings.destinationDivision',
            'routings.destinationOffice',
            'routings.destinationSection',
            'routings.logs.user',
            'routings.logs.actingBy:id,name',
            'taskType',
            'workflowTemplate',
        ]);

        // Check whether the current user is an assignee.
        $isAssignee = $task->assignments->contains('user_id', $userId);

        // The active workflow group and progress come from
        // WorkflowProgressService, the same rule the dashboards, the Action
        // Center and the forwarding / completion logic use.
        $activeGroup = $this->workflow()->activeGroupSummary($task);

        $activeWorkflowOrder = $activeGroup['order'];
        $activeGroupHasInternal = $activeGroup['has_internal'];
        $activeGroupHasExternal = $activeGroup['has_external'];
        $alreadyForwarded = $activeGroup['forwarded'];
        $forwardingGroupLabel = $activeGroup['label'];

        // Determine whether the assignee can forward the document.
        $canForwardDocument =
            $isAssignee &&
            $activeWorkflowOrder !== null &&
            ! $alreadyForwarded;

        $workflowProgress = $this->workflow()->progressDetail($task);

        // Data for the Edit Task modal (only the creator sees it).
        $isCreator = (int) $task->created_by === (int) $userId;

        // PAPs the creator can see (PapScope), plus the task's own PAP.
        $paps = $isCreator
            ? Pap::with(['activities' => fn($q) => $q->orderBy('title')])
            ->where(fn(Builder $q) => $q
                ->whereIn('paps.id', $this->creatablePaps($viewer)->select('paps.id'))
                ->when($task->pap_id, fn(Builder $own) => $own->orWhere('paps.id', $task->pap_id)))
            ->orderBy('name')
            ->get()
            : collect();

        // People pickers search the server as you type (lookup.users) when
        // the viewer may use it; they then only need the people already
        // chosen. Otherwise the full list is searched in the browser.
        $searchUsersRemotely = $isCreator && LookupController::canLookupUsers($viewer);

        $users = match (true) {
            ! $isCreator => collect(),
            $searchUsersRemotely => User::whereIn('id', $this->editModalChosenUserIds($request, $task))
                ->orderBy('name')
                ->get(),
            // Active people, plus anyone already on the task.
            default => User::where('is_active', true)
                ->orWhereIn('id', $this->editModalChosenUserIds($request, $task))
                ->orderBy('name')
                ->get(),
        };

        // Viewer roles drive which controls the page shows.
        $viewerRoles = $viewer->roles()->pluck('name');

        $isTaskAdmin = $viewerRoles
            ->intersect(self::ADMIN_ROLES)
            ->isNotEmpty();

        $statusName = $task->status?->name;
        $isTerminal = in_array($statusName, ['Completed', 'Cancelled'], true);

        // Reassignment is a supervisory action. reassign() still only accepts
        // the creator or the current primary assignee, so require both.
        $canReassign = ! $isTerminal
            && $viewerRoles->intersect(self::REASSIGN_ROLES)->isNotEmpty()
            && in_array((int) $userId, [
                (int) $task->created_by,
                (int) $task->assigned_to,
            ], true);

        $reassign = $canReassign
            ? $this->showReassignCandidates($task)
            : ['users' => collect(), 'scope' => null];

        $taskHeader = $this->showTaskHeader($task, $statusName, $isTerminal);

        // History tab: one merged timeline (task log + routing logs).
        $timeline = TaskHistoryTimeline::for($task);

        // Review tab: the workflow sequences in order, with their state.
        $reviewSteps = TaskReviewSteps::for($task, $activeWorkflowOrder, (bool) $alreadyForwarded);

        // The review the viewer can act on now (approve, return, mark
        // received): reviewerAction()'s checks plus the review being in the
        // currently active workflow group.
        $myReview = $task->reviews->first(fn(TaskReview $review) => (int) $review->reviewer_id === (int) $userId
            && $activeWorkflowOrder !== null
            && (int) $review->review_order === (int) $activeWorkflowOrder
            && $alreadyForwarded
            && $statusName !== 'For Revision'
            && ! in_array($review->status, ['Completed', 'Returned', 'Not Applicable'], true));

        // Breadcrumbs and Back: the ?from= origin when there is one, else
        // the record's hierarchy (PAPs › PAP › Activity) with Back to the
        // viewer's own list.
        $origin = $this->resolveOrigin($request->query('from'), $viewer);

        $taskHeader['breadcrumbs'] = array_merge(
            $origin['crumbs'] ?? $this->taskHierarchyCrumbs($viewer, $task, $taskHeader['parent']),
            [[$taskHeader['controlNo']]]
        );

        $taskHeader['back'] = $origin['back'] ?? $taskHeader['parent'];
        $taskHeader['papUrl'] = $this->canOpenPap($viewer, $task->pap) ? route('paps.show', $task->pap) : null;

        return view('tasks.show', [
            'linkedDocuments' => $this->linkedDocuments($viewer, $task),
            'canViewDocuments' => $viewer->can('viewAny', Document::class),
            'task' => $task,
            'isAssignee' => $isAssignee,
            'activeWorkflowOrder' => $activeWorkflowOrder,
            'activeGroupHasInternal' => $activeGroupHasInternal,
            'activeGroupHasExternal' => $activeGroupHasExternal,
            'alreadyForwarded' => $alreadyForwarded,
            'canForwardDocument' => $canForwardDocument,
            'forwardingGroupLabel' => $forwardingGroupLabel,
            'paps' => $paps,
            'users' => $users,
            'searchUsersRemotely' => $searchUsersRemotely,
            'taskTypes' => $taskTypes,
            'isTaskAdmin' => $isTaskAdmin,
            'isTerminal' => $isTerminal,
            'canReassign' => $canReassign,
            'reassignUsers' => $reassign['users'],
            'reassignScope' => $reassign['scope'],
            'taskHeader' => $taskHeader,
            'timeline' => $timeline,
            'reviewSteps' => $reviewSteps,
            'myReview' => $myReview,
            'workflowProgress' => $workflowProgress,
            'task_name' => $task->task_name,
        ]);
    }

    /**
     * Add a comment to the task's Comments tab. Anyone who may open the
     * task may comment (the same rule as the task page).
     *
     * POST /tasks/{task}/comments (tasks.comments.store, throttled). Writes
     * one task_comments row and redirects back to the Comments tab.
     */
    public function storeComment(Request $request, Task $task)
    {
        abort_unless(
            $this->canAccessTask($task),
            403,
            'You are not authorized to comment on this task.'
        );

        $validated = $request->validateWithBag('comment', [
            'comment' => ['required', 'string', 'max:2000'],
        ], [
            'comment.required' => 'Write your comment first.',
        ]);

        $task->comments()->create([
            'user_id' => Auth::id(),
            'comment' => trim($validated['comment']),
        ]);

        return redirect()
            ->to(route('tasks.show', ['task' => $task, 'tab' => 'comments']) . '#task-comments')
            ->with('success', 'Comment added.');
    }

    /**
     * People already chosen in the Edit Task modal: the values sent back
     * after a failed save, else the task's current assignees.
     *
     * @return array<int, int>
     */
    private function editModalChosenUserIds(Request $request, Task $task): array
    {
        $ids = $request->old('assigned_users');

        return $this->chosenUserIds(
            is_array($ids) ? $ids : $task->assignments->pluck('user_id')->all(),
            $request->old('primary_assignee_id', $task->assigned_to),
        );
    }

    /**
     * Valid user ids from a people picker's submitted values.
     *
     * @return list<int>
     */
    private function chosenUserIds(mixed $assigned, mixed $primary): array
    {
        $ids = is_array($assigned) ? $assigned : [];
        $ids[] = $primary;

        return collect($ids)
            ->filter(fn($id) => is_scalar($id) && ctype_digit((string) $id))
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Forward the task to its current workflow group (the first one not yet
     * satisfied): the first call sends it to the first reviewer group, later
     * calls forward each following group once the previous one is done.
     *
     * POST /tasks/{task}/submit-for-review (tasks.submit-for-review),
     * assigned personnel only. In one transaction: marks the group's Pending
     * external routings Dispatched (with a routing log each), records a
     * "Workflow Group Forwarded" activity log (which is what makes the
     * group's reviews actionable), and on the first forward also logs
     * "Submitted for Review" and sets the task status to For Review.
     * Afterwards notifies the group's internal reviewers who still need to
     * act (TaskSubmittedForReview). Redirects back with success or error.
     */
    public function submitForReview(Request $request, Task $task)
    {
        // Only assigned personnel may forward the document.
        $isAssigned = TaskAssignment::where('task_id', $task->id)
            ->where('user_id', Auth::id())
            ->exists();

        if (! $isAssigned) {
            abort(403, 'You are not authorized to forward this document.');
        }

        $validated = $request->validate([
            'remarks' => 'required|string|max:2000',
        ]);

        $senderName = Auth::user()->name;

        $result = DB::transaction(function () use ($task, $validated, $senderName) {

            // Fresh workflow state for this request.
            $task->load([
                'reviews.workflowStep',
                'routings.workflowStep',
                'activityLogs',
            ]);

            $workflow = $this->workflow();

            if ($workflow->workflowOrders($task)->isEmpty()) {
                return [
                    'error' => 'No workflow reviewers or external destinations are configured.',
                ];
            }

            // The first group that is not satisfied (any / all rule,
            // required routings): WorkflowProgressService::activeGroup.
            $activeOrder = $workflow->activeGroup($task);

            if ($activeOrder === null) {
                return [
                    'error' => 'All workflow groups have already been completed.',
                ];
            }

            // Prevent forwarding the same group twice.
            if ($workflow->isForwarded($task, $activeOrder)) {
                return [
                    'error' => 'This workflow group has already been forwarded. Wait for the group to complete before forwarding the next group.',
                ];
            }

            $reviews = TaskReview::with('reviewer')
                ->where('task_id', $task->id)
                ->where('review_order', $activeOrder)
                ->get();

            $routings = TaskRouting::with([
                'destinationDivision',
                'destinationOffice',
                'destinationSection',
            ])
                ->where('task_id', $task->id)
                ->where('review_order', $activeOrder)
                ->get();

            // Identify internal reviewers who still need to act.
            $reviewers = $reviews
                ->filter(function ($review) {
                    return ! in_array($review->status, [
                        'Completed',
                        'Not Applicable',
                    ]);
                })
                ->pluck('reviewer')
                ->filter()
                ->unique('id')
                ->values();

            // Count pending external destinations before dispatching.
            $dispatchedRoutingCount = $routings
                ->where('status', 'Pending')
                ->count();

            // Record the forwarding of external destinations.
            foreach ($routings as $routing) {

                if ($routing->status !== 'Pending') {
                    continue;
                }

                $previousStatus = $routing->status;

                $routing->update([
                    'status' => 'Dispatched',
                    'dispatched_by' => Auth::id(),
                    'dispatched_at' => now(),
                    'remarks' => $validated['remarks'],
                    'action_by' => Auth::id(),
                    'action_at' => now(),
                    'qr_token' => $routing->qr_token ?: bin2hex(random_bytes(32)),
                ]);

                TaskRoutingLog::create([
                    'task_routing_id' => $routing->id,
                    'user_id' => Auth::id(),
                    'action' => 'Document Dispatched',
                    'previous_status' => $previousStatus,
                    'new_status' => 'Dispatched',
                    'remarks' => $validated['remarks'],
                    'details' => [
                        'review_order' => $activeOrder,
                        'dispatched_by' => $senderName,
                        'dispatched_at' => now()->toDateTimeString(),
                    ],
                    'created_at' => now(),
                ]);
            }

            // Record the workflow forwarding action.
            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'Workflow Group Forwarded',
                'details' => [
                    'review_order' => $activeOrder,
                    'forwarded_by' => $senderName,
                    'remarks' => $validated['remarks'],
                    'internal_reviewers' => $reviewers->pluck('id')->values()->all(),
                    'external_routings' => $routings->pluck('id')->values()->all(),
                    'forwarded_at' => now()->toDateTimeString(),
                ],
            ]);

            // Preserve the existing initial submission log.
            $alreadySubmitted = TaskActivityLog::where('task_id', $task->id)
                ->where('action', 'Submitted for Review')
                ->exists();

            if (! $alreadySubmitted) {

                TaskActivityLog::create([
                    'task_id' => $task->id,
                    'user_id' => Auth::id(),
                    'action' => 'Submitted for Review',
                    'details' => [
                        'submitted_by' => $senderName,
                        'submitted_at' => now()->toDateTimeString(),
                    ],
                ]);

                $forReviewStatus = TaskStatus::where('name', 'For Review')->first();

                if ($forReviewStatus) {
                    $task->update([
                        'status_id' => $forReviewStatus->id,
                    ]);
                }
            }

            return [
                'success' => true,
                'reviewers' => $reviewers,
                'routing_count' => $dispatchedRoutingCount,
                'review_order' => $activeOrder,
            ];
        });

        if (isset($result['error'])) {
            return back()->with('error', $result['error']);
        }

        // Notify internal reviewers after the database transaction.
        foreach ($result['reviewers'] as $reviewer) {
            $reviewer->notify(
                new TaskSubmittedForReview($task, $senderName)
            );
        }

        return back()->with(
            'success',
            'Document forwarded successfully. Internal reviewers have been notified and external destinations have been dispatched.'
        );
    }

    /**
     * Resolve users belonging to a workflow assignment target (a user, or
     * everyone holding a role / office / division / position /
     * organizational unit), ordered by name. Used by store(), which turns
     * division and office targets into external routings before calling
     * this, so those two cases are not reached from there.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, User>
     *
     * @throws ValidationException for an unsupported assignment type
     */
    private function resolveReviewers(string $type, int $assignmentId)
    {
        $query = User::query();

        switch ($type) {

            case 'user':
                $query->whereKey($assignmentId);
                break;

            case 'role':
                $query->whereHas('roles', function ($roleQuery) use ($assignmentId) {
                    $roleQuery->where('roles.id', $assignmentId);
                });
                break;

            case 'office':
                $query->where('office_id', $assignmentId);
                break;

            case 'division':
                $query->where('division_id', $assignmentId);
                break;

            case 'position':
                $query->where('position_id', $assignmentId);
                break;

            case 'organizational_unit':
                $query->where('organizational_unit_id', $assignmentId);
                break;

            default:
                throw ValidationException::withMessages([
                    'workflow_template_id' => "Unsupported reviewer assignment type: {$type}.",
                ]);
        }

        return $query->orderBy('name')->get();
    }

    /**
     * Upload a file to the task (POST /tasks/{task}/attachments,
     * tasks.attachments.upload).
     *
     * Task creator or assigned personnel only, and not on a Completed or
     * Cancelled task. The file (max 20 MB) goes to Google Drive: a General
     * task's "General Tasks/FY {year}" folder, the linked activity's folder,
     * or the PAP's General Documents folder. Writes a task_attachments row
     * pointing at the Drive file and an "Attachment Uploaded" activity log.
     * A new attachment is also what resubmitForReview() requires after a
     * return. Redirects back.
     */
    public function uploadAttachment(
        Request $request,
        Task $task,
        GoogleDriveService $googleDrive
    ) {
        // Only the task creator or assigned personnel can upload.
        $userId = Auth::id();

        $canUpload =
            (int) $task->created_by === (int) $userId ||
            TaskAssignment::where('task_id', $task->id)
            ->where('user_id', $userId)
            ->exists();

        abort_unless($canUpload, 403, 'You are not authorized to upload attachments.');

        abort_if(
            in_array($task->status?->name, ['Completed', 'Cancelled'], true),
            422,
            'Files cannot be added to a completed or cancelled task.'
        );

        // Validate the uploaded file.
        $request->validate([
            'attachment' => ['required', 'file', 'max:20480'],
        ]);

        $file = $request->file('attachment');

        // Load the task's PAP and activity to pick the Drive folder.
        $task->loadMissing(['activity', 'pap']);

        // General task (no PAP): "General Tasks/FY {year}". Linked to an
        // activity: the activity folder. Otherwise the PAP's General
        // Documents folder.
        if (! $task->pap) {
            $driveFile = $googleDrive->uploadToFolder(
                $file,
                $googleDrive->ensureGeneralTaskFolder($this->generalTaskYearLabel($task))
            );
        } elseif ($task->activity) {
            $driveFile = $googleDrive->uploadActivityAttachment(
                $file,
                $task->pap,
                $task->activity
            );
        } else {
            $driveFile = $googleDrive->uploadTaskAttachment(
                $file,
                $task->pap
            );
        }

        // Save attachment information in BROMS.
        TaskAttachment::create([
            'task_id' => $task->id,
            'uploaded_by' => $userId,
            'original_name' => $driveFile['name'],
            'file_path' => 'google-drive',
            'google_drive_file_id' => $driveFile['id'],
            'mime_type' => $driveFile['mime_type'],
            'file_size' => $driveFile['size'] ?? $file->getSize(),
        ]);

        // Record the upload in task history.
        TaskActivityLog::create([
            'task_id' => $task->id,
            'user_id' => $userId,
            'action' => 'Attachment Uploaded',
            'details' => [
                'file_name' => $driveFile['name'],
            ],
        ]);

        return back()->with('success', 'Attachment uploaded successfully.');
    }

    /**
     * Download a task attachment from Google Drive (GET
     * /task-attachments/{attachment}/download, tasks.attachments.download).
     *
     * Task creator, assigned personnel or any reviewer of the task only (a
     * narrower rule than who may open the task page). Downloads the file
     * from Drive into memory and returns it as an attachment with its
     * stored name and MIME type.
     */
    public function downloadAttachment(TaskAttachment $attachment, GoogleDriveService $googleDrive)
    {
        $task = $attachment->task;

        // The task may be soft-deleted while its attachment rows remain.
        abort_unless($task, 404);

        $userId = Auth::id();

        $hasAccess =
            (int) $task->created_by === (int) $userId ||
            TaskAssignment::where('task_id', $task->id)
            ->where('user_id', $userId)
            ->exists() ||
            TaskReview::where('task_id', $task->id)
            ->where('reviewer_id', $userId)
            ->exists();

        abort_unless($hasAccess, 403);

        abort_unless($attachment->google_drive_file_id, 404);

        $fileContents = $googleDrive->downloadFile(
            $attachment->google_drive_file_id
        );

        return response($fileContents)
            ->header('Content-Type', $attachment->mime_type ?? 'application/octet-stream')
            ->header(
                'Content-Disposition',
                $this->contentDisposition(
                    HeaderUtils::DISPOSITION_ATTACHMENT,
                    $attachment->original_name
                )
            );
    }

    /**
     * Show a task attachment inline in the browser (GET
     * /tasks/attachments/{attachment}/preview, tasks.attachments.preview).
     *
     * Same access rule as downloadAttachment(). Only PDF, JPEG and PNG are
     * previewable (415 otherwise); the response is sent with nosniff and
     * no-store so the browser neither guesses the type nor caches the file.
     */
    public function previewAttachment(
        TaskAttachment $attachment,
        GoogleDriveService $googleDrive
    ) {
        $task = $attachment->task;

        // The task may be soft-deleted while its attachment rows remain.
        abort_unless($task, 404);

        $userId = Auth::id();

        $hasAccess =
            (int) $task->created_by === (int) $userId ||
            TaskAssignment::where('task_id', $task->id)
            ->where('user_id', $userId)
            ->exists() ||
            TaskReview::where('task_id', $task->id)
            ->where('reviewer_id', $userId)
            ->exists();

        abort_unless($hasAccess, 403);

        abort_unless($attachment->google_drive_file_id, 404);

        $allowedTypes = [
            'application/pdf',
            'image/jpeg',
            'image/png',
        ];

        abort_unless(
            in_array($attachment->mime_type, $allowedTypes),
            415,
            'This file type cannot be previewed.'
        );

        $fileContents = $googleDrive->downloadFile(
            $attachment->google_drive_file_id
        );

        return response($fileContents, 200)
            ->header(
                'Content-Type',
                $attachment->mime_type
            )
            ->header(
                'Content-Disposition',
                $this->contentDisposition(
                    HeaderUtils::DISPOSITION_INLINE,
                    $attachment->original_name
                )
            )
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Administrator override of one reviewer's status (PUT
     * /tasks/{task}/reviews/{review}/status, tasks.reviews.update-status).
     *
     * Roles::ADMIN only. Sets any review status with remarks and the
     * matching timestamp, logs "Reviewer Status Updated", then re-runs the
     * workflow completion rules, which may complete the task. Redirects back.
     */
    public function updateReviewerStatus(
        Request $request,
        Task $task,
        TaskReview $review
    ) {
        // Ensure the review belongs to this task.
        abort_unless((int) $review->task_id === (int) $task->id, 404);

        // Administrator override only (the form is shown only to admins).
        // Reviewers act on their own review through reviewerAction, which
        // enforces the forwarded-group and already-final rules.
        abort_unless(
            $this->userIsAdmin(Auth::user()),
            403,
            'Only a Super or System Administrator can override a reviewer status.'
        );

        $validated = $request->validate([
            'status' => [
                'required',
                Rule::in([
                    'Pending',
                    'Received',
                    'Completed',
                    'Returned',
                    'Not Applicable',
                ]),
            ],
            'remarks' => ['required', 'string', 'max:2000'],
        ]);

        $previousStatus = $review->status;
        $newStatus = $validated['status'];

        DB::transaction(function () use (
            $review,
            $task,
            $previousStatus,
            $newStatus,
            $validated
        ) {
            $review->status = $newStatus;
            $review->remarks = $validated['remarks'];

            if ($newStatus === 'Received') {
                $review->received_at = now();
            }

            if (in_array($newStatus, ['Completed', 'Not Applicable'])) {
                $review->reviewed_at = now();
            }

            if ($newStatus === 'Returned') {
                $review->returned_at = now();
            }

            $review->save();

            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'Reviewer Status Updated',
                'details' => [
                    'reviewer' => $review->reviewer->name ?? 'Unknown',
                    'previous_status' => $previousStatus,
                    'new_status' => $newStatus,
                    'remarks' => $validated['remarks'],
                ],
            ]);
        });

        $outcome = $this->workflow()->evaluateCompletion($task, (int) Auth::id());

        return back()->with('success', $outcome['completed']
            ? 'Reviewer status updated. Every required step is done, so the task is now Completed.'
            : 'Reviewer status updated successfully.');
    }

    /**
     * Update an external routing's status from the task page (PUT
     * /tasks/{task}/routings/{routing}/status, tasks.routings.update-status).
     *
     * Assigned personnel only. Sets the routing status and remarks, writes a
     * task_routing_logs entry and an "External Routing Status Updated"
     * activity log, then re-runs the workflow completion rules, which may
     * complete the task. Redirects back.
     */
    public function updateRoutingStatus(
        Request $request,
        Task $task,
        TaskRouting $routing
    ) {
        $isAssignee = TaskAssignment::where('task_id', $task->id)
            ->where('user_id', Auth::id())
            ->exists();

        abort_unless($isAssignee, 403);

        abort_unless((int) $routing->task_id === (int) $task->id, 404);

        $validated = $request->validate([
            'status' => [
                'required',
                Rule::in([
                    'Pending',
                    'Dispatched',
                    'Received',
                    'Completed',
                    'Returned',
                    'For Revision',
                    'On Hold',
                    'Cancelled',
                ]),
            ],
            'remarks' => ['required', 'string', 'max:2000'],
        ]);

        $previousStatus = $routing->status;
        $newStatus = $validated['status'];

        DB::transaction(function () use (
            $routing,
            $task,
            $previousStatus,
            $newStatus,
            $validated
        ) {
            $routing->status = $newStatus;
            $routing->remarks = $validated['remarks'];
            $routing->action_by = Auth::id();
            $routing->action_at = now();
            $routing->save();

            TaskRoutingLog::create([
                'task_routing_id' => $routing->id,
                'user_id' => Auth::id(),
                'action' => 'Routing Status Updated',
                'previous_status' => $previousStatus,
                'new_status' => $newStatus,
                'remarks' => $validated['remarks'],
                'details' => [
                    'updated_by' => Auth::user()->name,
                ],
            ]);

            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'External Routing Status Updated',
                'details' => [
                    'routing_id' => $routing->id,
                    'previous_status' => $previousStatus,
                    'new_status' => $newStatus,
                    'remarks' => $validated['remarks'],
                ],
            ]);
        });

        $outcome = $this->workflow()->evaluateCompletion($task, (int) Auth::id());

        return back()->with('success', $outcome['completed']
            ? 'External routing updated. Every required step is done, so the task is now Completed.'
            : 'External routing status updated successfully.');
    }

    /**
     * My Work > Waiting for my review (formerly the Action Center;
     * /my-work/reviews, old /my-reviews redirects here): tasks waiting on
     * the signed-in reviewer. Exactly
     * WorkflowProgressService::pendingReviews (active group, forwarded, not
     * For Revision, review Pending or Received), the same set the dashboard
     * counts. Read-only; returns the tasks.myreviews view.
     */
    public function myReviews(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        // One row per task (a reviewer can hold two reviews on one task),
        // paged like every other list (5 / 10 / 50 rows); the header count
        // uses $reviews->total().
        $reviews = $this->paginateCollection(
            $this->workflow()
                ->pendingReviews((int) $user->id)
                ->filter(fn(TaskReview $review) => $review->task !== null)
                ->unique('task_id')
                ->sortBy(fn(TaskReview $review) => $review->task->due_date?->timestamp ?? PHP_INT_MAX),
            $this->perPage($request),
            $request,
        );

        // The tasks on this page.
        $tasks = $reviews->getCollection()->map(fn(TaskReview $review) => $review->task)->values();

        $viewablePapIds = $this->viewablePapIds($user, $tasks->pluck('pap_id'));

        // Reviews that reach this user once the assignee forwards the step,
        // so an empty queue can say what is coming.
        $upNextCount = $this->workflow()->upNextReviews((int) $user->id)->unique('task_id')->count();

        return view('tasks.myreviews', [
            'reviews' => $reviews,
            'tasks' => $tasks,
            'viewablePapIds' => $viewablePapIds,
            'upNextCount' => $upNextCount,
            'daysWaiting' => fn(TaskReview $review) => $this->workflow()->daysWaiting($review),
        ]);
    }

    /**
     * A reviewer acts on their own review: mark it Received, Completed
     * (approve) or Returned (send back for revision).
     *
     * PUT /tasks/{task}/reviews/{review}/reviewer-action
     * (tasks.reviews.reviewer-action). Only the review's own reviewer, only
     * after their group was forwarded, not on an already final review, and
     * not while the task is For Revision. (show()'s $myReview additionally
     * requires the review to be in the active group; this action does not
     * check that.) Updates task_reviews and logs the action; a return also
     * sets the task to For Revision and notifies the primary assignee
     * (TaskReturnedToAssignee). Then applies the workflow completion rules
     * (an "any" step closes on one approval; the task completes when every
     * required step and routing is done). Redirects back.
     */
    public function reviewerAction(Request $request, Task $task, TaskReview $review)
    {
        abort_unless(
            (int) $review->task_id === (int) $task->id,
            404
        );

        // Only the assigned reviewer can update their own review.
        abort_unless(
            (int) $review->reviewer_id === (int) Auth::id(),
            403,
            'You are not authorized to update this review.'
        );

        $validated = $request->validate([
            'status' => 'required|in:Received,Completed,Returned',
            'remarks' => 'required|string|max:2000',
        ]);

        // Verify that this reviewer's group has been forwarded.
        $forwarded = TaskActivityLog::where('task_id', $task->id)
            ->where('action', 'Workflow Group Forwarded')
            ->get()
            ->contains(function ($log) use ($review) {
                return (int) data_get($log->details, 'review_order')
                    === (int) $review->review_order;
            });

        if (! $forwarded) {
            return back()->with(
                'error',
                'Your reviewer group has not yet received the document.'
            );
        }

        if (in_array($review->status, ['Completed', 'Returned', 'Not Applicable'])) {
            return back()->with(
                'error',
                'This review has already been finalized.'
            );
        }

        if ($task->status?->name === 'For Revision') {
            return back()->with(
                'error',
                'The document was returned for revision; wait for the resubmission.'
            );
        }

        $previousStatus = $review->status;
        $newStatus = $validated['status'];
        $reviewerName = Auth::user()->name;

        DB::transaction(function () use (
            $task,
            $review,
            $validated,
            $previousStatus,
            $newStatus
        ) {
            $review->status = $newStatus;
            $review->remarks = $validated['remarks'];

            if ($newStatus === 'Received') {
                $review->received_at = now();
            }

            if ($newStatus === 'Completed') {
                $review->reviewed_at = now();
            }

            if ($newStatus === 'Returned') {
                $review->returned_at = now();

                $revisionStatus = TaskStatus::where('name', 'For Revision')->first();

                if ($revisionStatus) {
                    $task->update([
                        'status_id' => $revisionStatus->id,
                    ]);
                }
            }

            $review->save();

            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => $newStatus === 'Returned'
                    ? 'Document Returned for Revision'
                    : 'Reviewer Status Updated',
                'details' => [
                    'reviewer_id' => Auth::id(),
                    'review_order' => $review->review_order,
                    'previous_status' => $previousStatus,
                    'new_status' => $newStatus,
                    'remarks' => $validated['remarks'],
                    'updated_at' => now()->toDateTimeString(),
                ],
            ]);
        });

        // Apply the workflow rules: an "any" step closes once one reviewer
        // completes it (the others become Not Applicable), and the task
        // completes when every required step and routing is done.
        $outcome = $this->workflow()->evaluateCompletion($task, (int) Auth::id());

        // Notify the primary assignee when the document is returned.
        if ($newStatus === 'Returned') {
            $assignee = $task->assignee;

            if ($assignee) {
                $assignee->notify(
                    new TaskReturnedToAssignee(
                        $task,
                        $reviewerName,
                        $validated['remarks']
                    )
                );
            }

            return back()->with(
                'success',
                'The document has been returned to the assignee for revision. The assignee has been notified.'
            );
        }

        $message = match (true) {
            $outcome['completed'] => 'Your review is recorded. Every required step is done, so the task is now Completed.',
            $outcome['not_applicable'] > 0 => 'Your review is recorded. This step needs only one approval, so the other reviewers in it no longer need to act.',
            default => 'Your review status has been updated successfully.',
        };

        return back()->with('success', $message);
    }

    /**
     * Send a returned document back to the reviewers who returned it
     * (POST /tasks/{task}/resubmit-for-review, tasks.resubmit-for-review).
     *
     * Assigned personnel only. Requires a returned review and a new
     * attachment uploaded after the latest return. Resets the Returned
     * reviews in the earliest returned group to Pending (other reviews in
     * that group keep their status), sets the task back to For Review,
     * logs "Document Resubmitted for Review" and notifies the reviewers who
     * returned it
     * (TaskSubmittedForReview). The group keeps its earlier forwarded log,
     * so its reviewers can act again at once. Redirects back.
     */
    public function resubmitForReview(Request $request, Task $task)
    {
        // Only assigned personnel may resubmit.
        $isAssigned = TaskAssignment::where('task_id', $task->id)
            ->where('user_id', Auth::id())
            ->exists();

        abort_unless(
            $isAssigned,
            403,
            'You are not authorized to resubmit this task.'
        );

        $validated = $request->validate([
            'remarks' => 'required|string|max:2000',
        ]);

        // Find the returned reviewer group.
        $returnedReviews = TaskReview::with('reviewer')
            ->where('task_id', $task->id)
            ->where('status', 'Returned')
            ->orderBy('review_order')
            ->get();

        if ($returnedReviews->isEmpty()) {
            return back()->with(
                'error',
                'There are no returned reviews awaiting resubmission.'
            );
        }

        // Only resubmit to the earliest returned workflow group.
        $returnedOrder = $returnedReviews->first()->review_order;

        $returnedReviews = $returnedReviews
            ->where('review_order', $returnedOrder)
            ->values();

        // Require a new attachment uploaded after the document was returned.
        $latestReturn = $returnedReviews
            ->max('returned_at');

        $newAttachmentExists = TaskAttachment::where('task_id', $task->id)
            ->where('created_at', '>', $latestReturn)
            ->exists();

        if (! $newAttachmentExists) {
            return back()->with(
                'error',
                'Please upload the revised document before resubmitting it for review.'
            );
        }

        $reviewerIds = $returnedReviews
            ->pluck('reviewer_id')
            ->unique()
            ->values();

        DB::transaction(function () use (
            $task,
            $returnedReviews,
            $validated,
            $returnedOrder
        ) {
            foreach ($returnedReviews as $review) {
                $review->update([
                    'status' => 'Pending',
                    'reviewed_at' => null,
                    'returned_at' => null,
                ]);
            }

            // Restore the task status.
            $forReviewStatus = TaskStatus::where('name', 'For Review')->first();

            if ($forReviewStatus) {
                $task->update([
                    'status_id' => $forReviewStatus->id,
                ]);
            }

            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'Document Resubmitted for Review',
                'details' => [
                    'review_order' => $returnedOrder,
                    'reviewer_ids' => $returnedReviews->pluck('reviewer_id')->values()->all(),
                    'resubmitted_by' => Auth::user()->name,
                    'remarks' => $validated['remarks'],
                    'resubmitted_at' => now()->toDateTimeString(),
                ],
            ]);
        });

        // Notify the reviewer or reviewers who returned the document.
        $reviewers = User::whereIn('id', $reviewerIds)->get();

        foreach ($reviewers as $reviewer) {
            $reviewer->notify(
                new TaskSubmittedForReview(
                    $task,
                    Auth::user()->name
                )
            );
        }

        return back()->with(
            'success',
            'The revised document has been resubmitted to the returning reviewer group.'
        );
    }

    /**
     * Liaison page reached by scanning the task's QR code (GET
     * /liaison/task/{token}, liaison.task.show).
     *
     * Any signed-in user holding the task's qr_review_token; the token
     * itself is the access check (no task membership is required). Shows
     * the task's external routings and their history so the liaison can
     * record receipt. Returns the tasks.liaison view; 404 for an unknown token.
     */
    public function liaisonView(string $token)
    {
        $task = Task::with([
            'pap',
            'routings.destinationDivision',
            'routings.destinationOffice',
            'routings.logs.user',
        ])
            ->where('qr_review_token', $token)
            ->firstOrFail();

        $organizationalUnits = WorkflowTemplateAssignee::with('organizationalUnit')
            ->where('assignment_type', 'organizational_unit')
            ->whereHas('workflowStep', function ($query) use ($task) {
                $query->where('workflow_template_id', $task->workflow_template_id);
            })
            ->get()
            ->pluck('organizationalUnit')
            ->filter()
            ->unique('id')
            ->values();



        return view('tasks.liaison', compact('task', 'organizationalUnits'));
    }
    /**
     * Record a liaison's update on one external routing from the QR page
     * (POST /liaison/task/{token}/routing/{routing}/update,
     * liaison.routing.update).
     *
     * Authorized by the task's QR token (the routing must belong to that
     * task); statuses are limited to LIAISON_ROUTING_STATUSES (or the
     * current one), and Completed needs a dispatched routing. Optionally
     * uploads a proof photo to Google Drive (activity / PAP folder, or the
     * General task "Liaison Proof" folder). Saves the receiving name,
     * remarks and timestamps on task_routings, writes a routing log with
     * user_id null (the receiver is recorded only as
     * task_routings.receiving_name), then re-runs the
     * workflow completion rules. Redirects to the liaison page.
     */
    public function liaisonUpdateRouting(
        Request $request,
        string $token,
        TaskRouting $routing,
        GoogleDriveService $googleDrive
    ) {
        // Find the task using its secure QR token.
        $task = Task::with('pap')
            ->where('qr_review_token', $token)
            ->firstOrFail();

        // Ensure this routing record belongs to the task.
        abort_unless((int) $routing->task_id === (int) $task->id, 404);

        // Liaisons may only set a limited set of statuses; re-submitting the
        // routing's current status (e.g. to attach a photo) is also accepted.
        $allowedStatuses = array_values(array_unique(array_filter([
            ...self::LIAISON_ROUTING_STATUSES,
            $routing->status,
        ])));

        // Validate submitted information.
        $validated = $request->validate([
            'status' => [
                'required',
                Rule::in($allowedStatuses),
            ],
            'photo' => [
                'nullable',
                'image',
                'max:10240',
            ],
            'remarks' => [
                'nullable',
                'string',
                'max:2000',
            ],
            'receiving_name' => [
                'required',
                'string',
                'max:255',
            ],
        ]);

        // A routing can only be completed once it has been dispatched/forwarded.
        $wasDispatched = $routing->dispatched_at !== null
            || in_array($routing->status, ['Dispatched', 'Received', 'Completed'], true);

        if ($validated['status'] === 'Completed' && ! $wasDispatched) {
            throw ValidationException::withMessages([
                'status' => 'This routing cannot be completed because it has not been dispatched yet.',
            ]);
        }

        $previousStatus = $routing->status;

        // Upload photo proof to Google Drive, if provided.
        $uploadedPhoto = null;

        if ($request->hasFile('photo')) {

            // Load the task's associated activity (its Drive folder).
            $task->loadMissing('activity');

            // Upload proof to the activity folder or General Documents;
            // a General task's proof goes to "General Tasks/FY {year}/Liaison Proof".
            $uploadedPhoto = $task->pap
                ? $googleDrive->uploadLiaisonProof(
                    $request->file('photo'),
                    $task->pap,
                    $task->activity
                )
                : $googleDrive->uploadToFolder(
                    $request->file('photo'),
                    $googleDrive->ensureGeneralTaskFolder($this->generalTaskYearLabel($task), 'Liaison Proof')
                );
        }

        // Update routing record.
        $routing->status = $validated['status'];
        $routing->remarks = $validated['remarks'] ?? null;
        $routing->receiving_remarks = $validated['remarks'] ?? null;
        // The QR page records the name the liaison types (receiving_name)
        // rather than the signed-in account, so action_by is left null.
        // (The route still requires sign-in.)
        $routing->action_by = null;
        $routing->action_at = now();
        $routing->receiving_name = $validated['receiving_name'];

        if ($validated['status'] === 'Dispatched' && ! $routing->dispatched_at) {
            $routing->dispatched_at = now();
        }

        if ($validated['status'] === 'Received' && ! $routing->received_at) {
            $routing->received_at = now();
        }

        if ($uploadedPhoto) {
            $routing->receiving_photo_drive_id = $uploadedPhoto['id'];
            $routing->receiving_photo_name = $uploadedPhoto['name'];
        }

        $routing->save();

        // Record the status change in routing history.
        TaskRoutingLog::create([
            'task_routing_id' => $routing->id,
            'user_id' => null,
            'action' => 'Liaison Routing Status Updated',
            'previous_status' => $previousStatus,
            'new_status' => $routing->status,
            'remarks' => $validated['remarks'] ?? null,
            'details' => [
                'photo_uploaded' => $uploadedPhoto !== null,
                'photo_drive_id' => $uploadedPhoto['id'] ?? null,
                'updated_at' => now()->toDateTimeString(),
            ],
            'created_at' => now(),
        ]);

        // Same completion rule as reviewer actions: the task completes once
        // every required review step and required routing is done.
        $this->workflow()->evaluateCompletion($task);

        return redirect()
            ->route('liaison.task.show', $token)
            ->with('success', 'Routing information successfully updated.');
    }

    /**
     * Start work on a task (POST /tasks/{task}/start, tasks.start).
     *
     * Assigned personnel only, and only from Pending; moves the task to
     * In Progress. Redirects back.
     */
    public function startTask(Task $task)
    {
        // Only assigned personnel can start the task.
        abort_unless(
            $task->assignments()
                ->where('user_id', Auth::id())
                ->exists(),
            403,
            'You are not authorized to start this task.'
        );

        // Only Pending tasks can be started.
        if ($task->status?->name !== 'Pending') {
            return back()->with('error', 'This task cannot be started.');
        }

        $inProgressStatus = TaskStatus::where('name', 'In Progress')->firstOrFail();

        $task->update([
            'status_id' => $inProgressStatus->id,
        ]);

        return back()->with('success', $task->controlNumber() . ' started. Its status is now In Progress.');
    }

    /**
     * PNG QR code for the task's liaison page (GET /tasks/{task}/qr-code,
     * tasks.qr-code), which a receiving office scans to record an external
     * routing.
     *
     * Anyone who may open the task. The code encodes the liaison.task.show
     * URL with the task's qr_review_token (on the liaison page the token
     * replaces the task-membership check; sign-in is still required), and
     * the image is sent uncached (no-store).
     */
    public function qrCode(Task $task)
    {
        abort_unless(
            $this->canAccessTask($task),
            403,
            'You are not authorized to view this task.'
        );

        abort_if(
            empty($task->qr_review_token),
            404,
            'QR code token not found for this task.'
        );

        $url = route('liaison.task.show', [
            'token' => $task->qr_review_token,
        ]);

        $qrCode = new QrCode(
            data: $url,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: 300,
            margin: 10,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
            foregroundColor: new Color(21, 59, 42),
            backgroundColor: new Color(255, 255, 255)
        );

        $writer = new PngWriter;
        $result = $writer->write($qrCode);

        $png = $result->getString();

        return response($result->getString(), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="task-qr-code.png"',
            'Content-Length' => strlen($result->getString()),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Hand the task to a new primary assignee (PATCH /tasks/{task}/reassign,
     * tasks.reassign).
     *
     * A REASSIGN_ROLES holder who is the task's creator or current primary
     * assignee, on a task that is not Completed or Cancelled. In one
     * transaction: demotes the previous primary to a regular assignee,
     * promotes or adds the new person as Primary in task_assignments,
     * updates tasks.assigned_to and logs "Reassigned"; TaskReassigned is
     * sent to the new primary after commit. Redirects back.
     */
    public function reassign(Request $request, Task $task)
    {
        $validated = $request->validate([
            'new_assignee_id' => [
                'required',
                'integer',
                'exists:users,id',
            ],
        ]);

        // Reassignment is a supervisory action on a live task: the viewer
        // needs a supervisory role AND must be the creator or the current
        // primary assignee. Same rule as $canReassign in show().
        $actorRoles = User::findOrFail(Auth::id())->roles()->pluck('name');

        abort_unless(
            $actorRoles->intersect(self::REASSIGN_ROLES)->isNotEmpty() &&
                in_array((int) Auth::id(), [(int) $task->created_by, (int) $task->assigned_to], true),
            403,
            'You are not allowed to reassign this task.'
        );

        abort_if(
            in_array($task->status?->name, ['Completed', 'Cancelled'], true),
            422,
            'Completed or cancelled tasks cannot be reassigned.'
        );

        $previousAssignee = User::findOrFail($task->assigned_to);
        $newAssignee = User::findOrFail($validated['new_assignee_id']);

        if ($previousAssignee->id === $newAssignee->id) {
            return back()->withErrors([
                'new_assignee_id' => 'This user is already the primary assignee.',
            ]);
        }

        DB::transaction(function () use (
            $task,
            $previousAssignee,
            $newAssignee
        ) {
            // Change the previous primary assignee to a regular assignee.
            TaskAssignment::where('task_id', $task->id)
                ->where('user_id', $previousAssignee->id)
                ->update([
                    'assignment_role' => 'Assignee',
                ]);

            // Check whether the new primary assignee is already assigned.
            $existingAssignment = TaskAssignment::where('task_id', $task->id)
                ->where('user_id', $newAssignee->id)
                ->first();

            if ($existingAssignment) {
                $existingAssignment->update([
                    'assignment_role' => 'Primary',
                    'assigned_by' => Auth::id(),
                ]);
            } else {
                TaskAssignment::create([
                    'task_id' => $task->id,
                    'user_id' => $newAssignee->id,
                    'assignment_role' => 'Primary',
                    'assigned_by' => Auth::id(),
                ]);
            }

            // Update the task's primary assignee.
            $task->update([
                'assigned_to' => $newAssignee->id,
            ]);

            // Record the reassignment.
            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'Reassigned',
                'details' => [
                    'previous_assignee_id' => $previousAssignee->id,
                    'previous_assignee_name' => $previousAssignee->name,
                    'new_assignee_id' => $newAssignee->id,
                    'new_assignee_name' => $newAssignee->name,
                ],
            ]);

            // Notify the new primary assignee after the transaction commits.
            DB::afterCommit(function () use (
                $task,
                $previousAssignee,
                $newAssignee
            ) {
                $newAssignee->notify(
                    new TaskReassigned(
                        $task,
                        $previousAssignee->name,
                        $newAssignee->name,
                        Auth::user()?->name ?? config('bro360.brand.short')
                    )
                );
            });
        });

        return back()->with(
            'success',
            $task->controlNumber() . ' reassigned to ' . $newAssignee->name . '.'
        );
    }

    /**
     * Old edit page address (GET /tasks/{task}/edit, tasks.edit). Creator
     * only; the edit form now lives in a modal on the task page, so this
     * redirects there.
     */
    public function edit(Task $task)
    {
        // Only the task creator can edit the task.
        abort_unless(
            (int) $task->created_by === (int) Auth::id(),
            403,
            'You are not authorized to edit this task.'
        );

        // The edit form lives in a modal on the task details page.
        return redirect()->route('tasks.show', $task);
    }

    /**
     * Update task information without resetting its workflow (PUT
     * /tasks/{task}, tasks.update), from the Edit modal on the task page.
     *
     * Creator only. Saves placement (General / PAP / activity), description,
     * priority, dates, task type (the title follows the type) and assignees:
     * task_assignments rows for people removed are deleted, the rest are
     * upserted with Primary / Assignee. Existing reviews and routings are
     * left untouched; only workflow_template_id on the task is updated.
     * Logs "Task Updated" and redirects to the task page.
     */
    public function update(Request $request, Task $task)
    {
        // Only the task creator can edit the task.
        abort_unless(
            (int) $task->created_by === (int) Auth::id(),
            403,
            'You are not authorized to edit this task.'
        );

        $validated = $request->validate(array_merge($this->placementRules($request), [
            'description' => [
                'nullable',
                'string',
            ],

            'priority' => [
                'required',
                Rule::in(['Low', 'Normal', 'High', 'Urgent']),
            ],

            'assigned_users' => [
                'required',
                'array',
                'min:1',
            ],

            'assigned_users.*' => [
                'required',
                'integer',
                'distinct',
                // People already on the task stay allowed after their
                // account is deactivated, so other edits still save.
                $this->assignableUserRule($task),
            ],

            'primary_assignee_id' => [
                'required',
                'integer',
                Rule::in($request->input('assigned_users', [])),
            ],

            'start_date' => [
                'nullable',
                'date',
            ],

            'due_date' => [
                'nullable',
                'date',
                'after_or_equal:start_date',
            ],

            'task_type_id' => ['required', 'exists:task_types,id'],
        ]), $this->placementMessages());

        $placement = $this->resolvePlacement($validated, Auth::user(), $task);

        $taskType = TaskType::with('workflowTemplate.steps')
            ->where('is_active', true)
            ->findOrFail($validated['task_type_id']);

        // The type's own workflow; a task whose type has none keeps the
        // workflow it was created with.
        $workflowTemplate = app(TaskWorkflowCatalog::class)->usableWorkflow($taskType)
            ?? ((int) $taskType->id === (int) $task->task_type_id ? $task->workflowTemplate : null);

        if (! $workflowTemplate) {
            throw ValidationException::withMessages([
                'task_type_id' => 'The selected task title does not have a valid active workflow.',
            ]);
        }

        $validated['pap_id'] = $placement['pap_id'];
        $validated['pap_activity_id'] = $placement['pap_activity_id'];
        $validated['kind'] = $placement['kind'];

        DB::transaction(function () use ($task, $validated, $taskType, $workflowTemplate) {

            // Update basic task information.
            $task->update([
                'kind' => $validated['kind'],
                'pap_id' => $validated['pap_id'],
                'pap_activity_id' => $validated['pap_activity_id'] ?? null,
                'description' => $validated['description'] ?? null,
                'priority' => $validated['priority'],
                'assigned_to' => $validated['primary_assignee_id'],
                'start_date' => $validated['start_date'] ?? null,
                'due_date' => $validated['due_date'] ?? null,
                'task_type_id' => $taskType->id,
                'title' => $taskType->title,
                'workflow_template_id' => $workflowTemplate->id,
            ]);

            // Synchronize assigned personnel.
            TaskAssignment::where('task_id', $task->id)
                ->whereNotIn('user_id', $validated['assigned_users'])
                ->delete();

            foreach ($validated['assigned_users'] as $userId) {

                TaskAssignment::updateOrCreate(
                    [
                        'task_id' => $task->id,
                        'user_id' => $userId,
                    ],
                    [
                        'assignment_role' => (int) $userId === (int) $validated['primary_assignee_id']
                            ? 'Primary'
                            : 'Assignee',
                        'assigned_by' => Auth::id(),
                    ]
                );
            }

            // Record the update in task history.
            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => Auth::id(),
                'action' => 'Task Updated',
                'details' => [
                    'updated_by' => Auth::user()->name,
                    'updated_at' => now()->toDateTimeString(),
                ],
            ]);
        });

        return redirect()
            ->route('tasks.show', $task->id)
            ->with('success', 'Task information updated successfully.');
    }

    /**
     * Roles allowed to remove a task permanently (and its Drive files).
     */
    private const PERMANENT_DELETE_ROLES = Roles::ADMIN;

    /**
     * Delete a task (soft delete).
     *
     * The row and everything attached to it (reviews, routings, attachments,
     * Drive files) stay in place so the record can still be recovered or
     * removed for good by an administrator through forceDestroy(). Files are
     * only cleaned up on a permanent delete.
     *
     * DELETE /tasks/{task} (tasks.destroy); who may delete is decided by
     * canDeleteTask(). Logs "Task Deleted" (index() reads it to show who
     * deleted a task) before the soft delete, and redirects to tasks.index.
     */
    public function destroy(Task $task)
    {
        abort_unless($this->canDeleteTask($task), 403, 'You are not authorized to delete this task.');

        $user = Auth::user();

        DB::transaction(function () use ($task, $user) {
            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => $user->id,
                'action' => 'Task Deleted',
                'details' => [
                    'deleted_by' => $user->name,
                    'deleted_at' => now()->toDateTimeString(),
                ],
            ]);

            $task->delete();
        });

        return redirect()
            ->route('tasks.index')
            ->with('success', 'Task "' . $task->title . '" deleted. Its files are kept on Google Drive.');
    }

    /**
     * Who may soft-delete a task:
     *
     *  - Administrators: any task.
     *  - The creator, even without tasks.delete, while the task is still
     *    Pending and no review or routing has moved past Pending (nothing
     *    has started, so nobody else's work is lost).
     *  - A creator holding tasks.delete: their own task at any stage.
     *  - A Sector Head or Division Head holding tasks.delete: tasks inside
     *    their sector or division (PapScope).
     *
     * Staff and Supervisor roles are not seeded with tasks.delete, so for
     * them only the "own, not started" rule applies. index() exposes this
     * as $canDelete so the Delete button matches.
     */
    private function canDeleteTask(Task $task): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        if ($this->userIsAdmin($user)) {
            return true;
        }

        $isCreator = (int) $task->created_by === (int) $user->id;

        if (! $user->can('tasks.delete')) {
            return $isCreator && $this->taskNotStarted($task);
        }

        if ($isCreator) {
            return true;
        }

        $scope = app(PapScope::class);

        if (! in_array($scope->level($user), ['sector', 'division'], true)) {
            return false;
        }

        return $scope->applyToTasks(Task::query(), $user)
            ->whereKey($task->getKey())
            ->exists();
    }

    /**
     * A task is "not started" while its status is Pending and every review
     * and external routing is still Pending (not forwarded, received,
     * completed or returned).
     */
    private function taskNotStarted(Task $task): bool
    {
        $task->loadMissing(['status', 'reviews', 'routings']);

        return $task->status?->name === 'Pending'
            && $task->reviews->every(fn($review) => $review->status === 'Pending')
            && $task->routings->every(fn($routing) => $routing->status === 'Pending');
    }

    /**
     * Restore a soft-deleted task (administrators only).
     *
     * Route (integrator): PATCH /tasks/{task}/restore -> tasks.restore.
     * $task is the raw id so a soft-deleted task resolves.
     */
    public function restore(int|string $task)
    {
        abort_unless(
            $this->userIsAdmin(Auth::user()),
            403,
            'Only a system administrator can restore a deleted task.'
        );

        $task = Task::onlyTrashed()->findOrFail((int) $task);
        $user = Auth::user();

        DB::transaction(function () use ($task, $user) {
            $task->restore();

            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => $user->id,
                'action' => 'Task Restored',
                'details' => [
                    'restored_by' => $user->name,
                    'restored_at' => now()->toDateTimeString(),
                ],
            ]);
        });

        return redirect()
            ->route('tasks.index', ['show' => 'deleted'])
            ->with('success', 'Task "' . $task->title . '" restored.');
    }

    /**
     * Permanently delete a task (administrators only), including one that
     * was already soft-deleted. Database rows go in one transaction; the
     * task's files on Google Drive and on local disk are cleaned up only
     * after that commit, and a file that cannot be removed is logged without
     * undoing the delete.
     *
     * Route (integrator): DELETE /tasks/{task}/permanent -> tasks.force-destroy.
     * $task is the raw id so a soft-deleted task still resolves.
     */
    public function forceDestroy(int|string $task, GoogleDriveService $googleDrive)
    {
        abort_unless(
            $this->userIsAdmin(Auth::user()),
            403,
            'Only a system administrator can delete a task permanently.'
        );

        $task = Task::withTrashed()->with('pap')->findOrFail((int) $task);

        $files = $this->collectTaskFiles($task);
        $taskId = $task->id;
        $title = $task->title;
        // Return to the list the admin came from.
        $backTo = $task->trashed() ? ['show' => 'deleted'] : [];

        // Snapshot kept for the audit trail: the task's own activity log is
        // removed with it (FK cascade), so this is the record of who removed
        // what. See NEEDS FROM INTEGRATOR: a system-level audit table.
        $auditRecord = [
            'task_id' => $taskId,
            'title' => $title,
            'pap_code' => $task->pap?->controlNumber(),
            'pap_name' => $task->pap?->name,
            'was_soft_deleted_at' => $task->deleted_at?->toDateTimeString(),
            'deleted_by_id' => Auth::id(),
            'deleted_by' => Auth::user()->name,
            'deleted_at' => now()->toDateTimeString(),
            'attachments' => $task->attachments()->count(),
            'routings' => $task->routings()->count(),
            'drive_files' => count($files['drive']),
            'local_files' => count($files['local']),
        ];

        try {
            DB::transaction(function () use ($task) {
                foreach ($task->routings()->get() as $routing) {
                    $routing->logs()->delete();
                }

                $task->routings()->delete();
                $task->assignments()->delete();
                $task->reviews()->delete();
                $task->comments()->delete();
                $task->attachments()->delete();
                $task->activityLogs()->delete();

                foreach ($task->documents()->withTrashed()->get() as $document) {
                    // Clear the version pointers before deleting the versions.
                    $document->current_version_id = null;
                    $document->approved_version_id = null;
                    $document->save();

                    $document->versions()->delete();
                    $document->forceDelete();
                }

                $task->forceDelete();
            });
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('tasks.index', $backTo)
                ->with('error', 'The task could not be deleted permanently. Nothing was removed.');
        }

        $result = $this->removeTaskFiles($files, $googleDrive, $taskId);
        $skipped = $result['skipped_no_drive'];
        $failed = $result['failed'];

        Log::notice('Task permanently deleted.', $auditRecord + [
            'drive_files_left_no_connection' => $skipped,
            'files_not_removed' => $failed,
        ]);

        $message = 'Task "' . $title . '" deleted permanently.';

        if ($skipped > 0) {
            $message .= ' ' . $skipped . ' Drive ' . ($skipped === 1 ? 'file was' : 'files were')
                . ' left in the BROMS Drive folder because Google Drive is not connected'
                . ' (Settings → Google Drive).';
        }

        if ($failed > 0) {
            $message .= ' ' . $failed . ' ' . ($failed === 1 ? 'file' : 'files')
                . ' could not be moved to the Drive trash; IT can find the file IDs in the'
                . ' application log under task #' . $taskId . '.';
        }

        return redirect()
            ->route('tasks.index', $backTo)
            ->with($skipped + $failed > 0 ? 'warning' : 'success', $message);
    }

    /**
     * Every stored file that belongs to a task: attachments, liaison
     * receiving photos and document versions.
     *
     * @return array{drive: array<int, string>, local: array<int, string>}
     */
    private function collectTaskFiles(Task $task): array
    {
        $drive = [];
        $local = [];

        foreach ($task->attachments()->get() as $attachment) {
            if ($attachment->google_drive_file_id) {
                $drive[] = $attachment->google_drive_file_id;
            } elseif ($attachment->file_path && $attachment->file_path !== 'google-drive') {
                $local[] = $attachment->file_path;
            }
        }

        foreach ($task->routings()->get() as $routing) {
            if ($routing->receiving_photo_drive_id) {
                $drive[] = $routing->receiving_photo_drive_id;
            }
        }

        foreach ($task->documents()->withTrashed()->with('versions')->get() as $document) {
            foreach ($document->versions as $version) {
                if ($version->drive_file_id) {
                    $drive[] = $version->drive_file_id;
                }
            }
        }

        return [
            'drive' => array_values(array_unique($drive)),
            'local' => array_values(array_unique($local)),
        ];
    }

    /**
     * Remove collected files. Never throws: each failure is logged and
     * counted. Drive files are moved to the Drive trash (recoverable there
     * for 30 days) rather than erased outright.
     *
     * @param  array{drive: array<int, string>, local: array<int, string>}  $files
     * @return array{skipped_no_drive: int, failed: int} Drive files left
     *                                                   because no Drive account is connected, and files whose removal
     *                                                   raised an error
     */
    private function removeTaskFiles(array $files, GoogleDriveService $googleDrive, int $taskId): array
    {
        $failed = 0;
        $skipped = 0;

        if ($files['drive'] !== []) {
            try {
                $connected = GoogleDriveSetting::current() !== null;
            } catch (\Throwable) {
                $connected = false;
            }

            if (! $connected) {
                Log::warning('Task files left on Google Drive: no Drive account is connected.', [
                    'task_id' => $taskId,
                    'drive_file_ids' => $files['drive'],
                ]);
                $skipped = count($files['drive']);
            } else {
                foreach ($files['drive'] as $fileId) {
                    try {
                        $this->trashDriveFile($googleDrive, $fileId);
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::warning('Could not remove a task file from Google Drive.', [
                            'task_id' => $taskId,
                            'drive_file_id' => $fileId,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        foreach ($files['local'] as $path) {
            // Only plain relative paths inside the app's own disks.
            if (str_contains($path, '..') || str_starts_with($path, '/') || preg_match('/^[a-z]+:/i', $path)) {
                continue;
            }

            try {
                foreach (['local', 'public'] as $disk) {
                    $storage = Storage::disk($disk);

                    if ($storage->exists($path)) {
                        $storage->delete($path);
                    }
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('Could not remove a local task file.', [
                    'task_id' => $taskId,
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['skipped_no_drive' => $skipped, 'failed' => $failed];
    }

    /**
     * Move one Drive file to the Drive trash. Uses GoogleDriveService::trashFile()
     * when the service provides it; otherwise calls the Drive API through the
     * service's authenticated client.
     */
    private function trashDriveFile(GoogleDriveService $googleDrive, string $fileId): void
    {
        if (method_exists($googleDrive, 'trashFile')) {
            $googleDrive->trashFile($fileId);

            return;
        }

        $drive = new Drive($googleDrive->getClient());

        $drive->files->update(
            $fileId,
            new DriveFile(['trashed' => true]),
            ['supportsAllDrives' => true]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Task detail page helpers (used by show() only)
    |--------------------------------------------------------------------------
    */

    /**
     * Header facts for the task detail page: control number, due-date
     * signal, and the parent page the breadcrumb and Back link return to.
     */
    private function showTaskHeader(Task $task, ?string $statusName, bool $isTerminal): array
    {
        $userId = (int) Auth::id();

        $controlNo = $task->controlNumber();

        $due = null;

        if ($task->due_date) {
            $dueDate = $task->due_date->copy()->startOfDay();
            $today = now()->startOfDay();
            $days = (int) abs($today->diffInDays($dueDate));
            $plural = fn(int $n) => $n . ' ' . ($n === 1 ? 'day' : 'days');

            $note = null;
            $tone = 'muted';

            if ($statusName === 'Completed') {
                $note = $task->completed_at
                    ? 'Completed ' . $task->completed_at->display()
                    : null;
            } elseif (! $isTerminal) {
                if ($dueDate->lt($today)) {
                    $note = 'Overdue by ' . $plural($days);
                    $tone = 'danger';
                } elseif ($dueDate->equalTo($today)) {
                    $note = 'Due today';
                    $tone = 'warning';
                } elseif ($days === 1) {
                    $note = 'Due tomorrow';
                    $tone = 'warning';
                } elseif ($days <= 7) {
                    $note = 'Due in ' . $plural($days);
                }
            }

            $due = [
                'date' => $task->due_date->display(),
                'iso' => $task->due_date->format('Y-m-d'),
                'note' => $note,
                'tone' => $tone,
            ];
        }

        // Parent page: the viewer's own My Work tab when they work on or
        // review this task, else the All Tasks list.
        if ($task->assignments->contains('user_id', $userId)) {
            $parent = ['label' => self::MY_WORK_TASKS_LABEL, 'url' => route('my-work.tasks')];
        } elseif ($task->reviews->contains('reviewer_id', $userId)) {
            $parent = ['label' => self::MY_WORK_REVIEWS_LABEL, 'url' => route('my-work.reviews')];
        } else {
            $parent = ['label' => 'Tasks', 'url' => route('tasks.index')];
        }

        return [
            'controlNo' => $controlNo,
            'status' => $statusName ?? 'Pending',
            'due' => $due,
            'priority' => $task->priority ?: 'Normal',
            'parent' => $parent,
        ];
    }

    /**
     * Documents linked to this task (document_links, related_type "task"),
     * limited to the ones the viewer may open: documents.view plus
     * Document::visibleTo, the same rule as DocumentPolicy::view.
     */
    private function linkedDocuments(User $user, Task $task): Collection
    {
        if (! $user->can('viewAny', Document::class)) {
            return collect();
        }

        return Document::query()
            ->visibleTo($user)
            ->whereHas('links', fn($q) => $q
                ->whereIn('related_type', ['task', Task::class])
                ->where('related_id', $task->id))
            ->with(['holderOffice', 'holderDivision', 'holderUnit', 'holderUser'])
            ->orderByDesc('updated_at')
            ->get();
    }

    /**
     * Active personnel the primary assignee can be handed to, scoped to the
     * division of the current assignee (then the PAP's division, then the
     * office). Falls back to all active users only when no scope applies.
     */
    private function showReassignCandidates(Task $task): array
    {
        $base = fn() => User::query()
            ->with(['organizationalUnit', 'position'])
            ->where('is_active', true)
            ->when($task->assigned_to, fn($q) => $q->where('id', '!=', $task->assigned_to))
            ->orderBy('name');

        $anchor = $task->assignee ?? $task->creator;

        $divisionId = $anchor?->division_id ?? $task->pap?->division_id;

        if ($divisionId) {
            $users = $base()->where('division_id', $divisionId)->get();

            if ($users->isNotEmpty()) {
                $name = $anchor?->division_id
                    ? $anchor->division?->name
                    : $task->pap?->division?->name;

                return ['users' => $users, 'scope' => $name ?: 'this division'];
            }
        }

        if ($anchor?->office_id) {
            $users = $base()->where('office_id', $anchor->office_id)->get();

            if ($users->isNotEmpty()) {
                return ['users' => $users, 'scope' => $anchor->office?->name ?: 'this sector'];
            }
        }

        return ['users' => $base()->get(), 'scope' => null];
    }
}
