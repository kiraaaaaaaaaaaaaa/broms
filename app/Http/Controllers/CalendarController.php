<?php

namespace App\Http\Controllers;

use App\Models\CalendarEvent;
use App\Models\PapActivity;
use App\Models\Task;
use App\Models\User;
use App\Services\PapScope;
use App\Services\WorkflowProgressService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use App\Services\HolidayService;
use Illuminate\Support\Facades\Log;

/**
 * Calendar of PAP activities and task schedules, limited to what the
 * viewer may open:
 *   activities  PapActivity::visibleTo (same rule as activities.show)
 *   tasks       hierarchy scope (PapScope::applyToTasks) plus tasks the user
 *               created, holds or reviews, then filtered with
 *               WorkflowProgressService::canOpenTask so no event links to a 403.
 *   office      office calendar entries (CalendarEvent::visibleTo: everyone,
 *               the user's sector or division; calendar.manage sees all).
 *               They have no page of their own: a click opens a details
 *               dialog, and managers can edit, move and delete them there.
 *
 * Every event carries extendedProps.kind (activity | task | office) for the
 * legend and filters.
 *
 * Both routes are open to every signed-in user (no can: middleware); the
 * scoping above is what limits the data. Read-only: entries are managed in
 * CalendarEventController.
 */
class CalendarController extends Controller
{
    /** PapScope supplies the hierarchy scope for tasks and the scope label. */
    public function __construct(private PapScope $scope) {}

    /** FullCalendar views the page offers, and the ?view= values it accepts. */
    public const VIEWS = ['dayGridMonth', 'timeGridWeek', 'listMonth'];

    /**
     * ?view= and ?date= (Y-m-d) keep the calendar where the user left it,
     * so Back, a refresh or a shared link reopens the same month or week.
     * Anything else falls back to this month.
     *
     * GET /calendar (calendar.index). Returns the calendar.index view (the
     * events themselves load from events()); calendar.manage users also get
     * the Add / Edit entry dialog options.
     */
    public function index(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        $view = $request->query('view');
        $date = $request->query('date');

        $initialDate = null;

        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            // Round-trip check rejects dates PHP would roll over (2026-02-30).
            try {
                $parsed = Carbon::createFromFormat('!Y-m-d', $date);
                $initialDate = $parsed && $parsed->format('Y-m-d') === $date ? $date : null;
            } catch (\Throwable) {
                $initialDate = null;
            }
        }

        $canManageEntries = Gate::allows('calendar.manage');

        return view('calendar.index', [
            'scopeLabel' => $this->scope->describe($user),
            'initialView' => is_string($view) && in_array($view, self::VIEWS, true) ? $view : 'dayGridMonth',
            'initialDate' => $initialDate,
            'showsActivities' => Gate::allows('activities.view'),
            'canManageEntries' => $canManageEntries,
            // Add / Edit entry dialogs (managers only).
            ...($canManageEntries ? CalendarEventController::formOptions() : []),
        ]);
    }

    /**
     * FullCalendar event feed. GET /calendar/events (calendar.events), any
     * signed-in user. FullCalendar sends the visible range as ?start=&end=;
     * ?tasks= / ?activities= / ?office= (default on) toggle each kind.
     * Activities need activities.view; tasks are limited to visibleTasks()
     * and canOpenTask(); office entries to CalendarEvent::visibleTo.
     * Returns a JSON array of FullCalendar event objects.
     */
    public function events(Request $request, WorkflowProgressService $workflow, HolidayService $holidayService)
    {
        $request->validate([
            'start' => 'nullable|date',
            'end' => 'nullable|date',
            'tasks' => 'nullable|boolean',
            'activities' => 'nullable|boolean',
            'office' => 'nullable|boolean',
            'holidays' => 'nullable|boolean',
        ]);

        /** @var User $user */
        $user = Auth::user();

        $start = $request->filled('start') ? Carbon::parse($request->start)->toDateString() : null;
        $end = $request->filled('end') ? Carbon::parse($request->end)->toDateString() : null;
        $withTasks = $request->boolean('tasks', true);
        $withActivities = $request->boolean('activities', true);
        $withOffice = $request->boolean('office', true);
        $withHolidays = $request->boolean('holidays', true);

        $activityEvents = collect();

        if ($withActivities && Gate::allows('activities.view')) {
            $activityEvents = PapActivity::query()
                ->overlapping($start, $end)
                ->where(fn($q) => $q->whereNotNull('start_date')->orWhereNotNull('end_date'))
                ->with('pap:id,pap_code')
                ->get()
                ->map(function (PapActivity $activity) {
                    // A one-sided date range shows as a single day; FullCalendar's
                    // all-day end is exclusive, hence the +1 day.
                    $eventStart = $activity->start_date ?? $activity->end_date;
                    $eventEnd = $activity->end_date ?? $eventStart;

                    return [
                        'id' => 'activity-' . $activity->id,
                        'title' => $activity->title,
                        'start' => $eventStart->toDateString(),
                        'end' => $eventEnd->copy()->addDay()->toDateString(),
                        'allDay' => true,
                        'url' => route('activities.show', $activity),
                        'backgroundColor' => '#1c5038',
                        'borderColor' => '#1c5038',
                        'extendedProps' => [
                            'kind' => 'activity',
                            'type' => 'PAP Activity',
                            'pap' => $activity->pap?->pap_code,
                        ],
                    ];
                });
        }

        $taskEvents = collect();

        if ($withTasks) {
            // Range overlap on start_date .. due_date, treating a missing end
            // as open so tasks with only one date still show.
            $taskEvents = Task::query()
                ->when($start, fn($q) => $q->where(fn($w) => $w->whereNull('tasks.due_date')->orWhereDate('tasks.due_date', '>=', $start)))
                ->when($end, fn($q) => $q->where(fn($w) => $w->whereNull('tasks.start_date')->orWhereDate('tasks.start_date', '<=', $end)))
                ->where(fn($q) => $q->whereNotNull('tasks.start_date')->orWhereNotNull('tasks.due_date'))
                ->with(['pap:id,pap_code,division_id', 'assignments', 'reviews'])
                ->get()
                // Final per-task check so no event links to a task page that would 403.

                ->map(function (Task $task) {
                    $eventStart = $task->start_date ?? $task->due_date;
                    $eventEnd = $task->due_date ?? $eventStart;

                    return [
                        'id' => 'task-' . $task->id,
                        'title' => $task->task_name,
                        'start' => Carbon::parse($eventStart)->toDateString(),
                        'end' => Carbon::parse($eventEnd)->addDay()->toDateString(),
                        'allDay' => true,
                        'url' => route('tasks.show', ['task' => $task, 'from' => 'calendar']),
                        // #8a6a1f: ~5:1 with the white event text (WCAG AA).
                        'backgroundColor' => '#8a6a1f',
                        'borderColor' => '#8a6a1f',
                        'extendedProps' => [
                            'kind' => 'task',
                            'type' => 'Task',
                            // General tasks have no PAP: shown as "Task (General)".
                            'pap' => $task->pap?->pap_code ?? ($task->isGeneral() ? 'General' : null),
                        ],
                    ];
                });
        }

        $officeEvents = collect();

        if ($withOffice) {
            $canManage = Gate::allows('calendar.manage');

            $officeEvents = CalendarEvent::query()

                ->overlapping($start, $end)
                ->with(['office:id,name', 'division:id,name'])
                ->orderBy('starts_at')
                ->get()
                ->map(fn(CalendarEvent $event) => $event->toCalendarEvent($canManage));
        }


        $holidayEvents = collect();

        if ($withHolidays) {
            try {
                $startYear = $start
                    ? Carbon::parse($start)->year
                    : now()->year;

                $endYear = $end
                    ? Carbon::parse($end)->year
                    : $startYear;

                if ($endYear >= $startYear) {
                    foreach (range($startYear, $endYear) as $year) {

                        $holidays = $holidayService
                            ->getPhilippineHolidays($year);

                        $yearEvents = collect($holidays)
                            ->filter(function ($holiday) use ($start, $end) {
                                $date = $holiday['date'];

                                return (!$start || $date >= $start)
                                    && (!$end || $date < $end);
                            })
                            ->map(function ($holiday) {

                                return [
                                    'id' => 'holiday-' . md5(
                                        $holiday['date'] . $holiday['name']
                                    ),

                                    'title' => $holiday['name'],
                                    'start' => $holiday['date'],
                                    'allDay' => true,

                                    'backgroundColor' => '#a83232',
                                    'borderColor' => '#a83232',
                                    'textColor' => '#ffffff',

                                    'extendedProps' => [
                                        'kind' => 'holiday',
                                        'type' => 'Philippine Holiday',
                                        'nationalHoliday' => $holiday['nationalHoliday'],
                                        'holidayTypes' => $holiday['holidayTypes'],
                                        'subdivisionCodes' => $holiday['subdivisionCodes'],
                                    ],
                                ];
                            });

                        $holidayEvents = $holidayEvents->concat($yearEvents);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Nager.Date API retrieval failed.', [
                    'message' => $e->getMessage(),
                ]);
            }
        }




        return response()->json($activityEvents->concat($taskEvents)->concat($officeEvents)->concat($holidayEvents)->values());
    }

    /**
     * Tasks in the user's hierarchy scope, plus tasks they personally hold
     * (primary assignee, co-assignee, creator or reviewer). Admins see all.
     * This is a coarse SQL pre-filter; events() still applies canOpenTask().
     *
     * @return Builder<Task>
     */
    private function visibleTasks(User $user): Builder
    {
        if ($this->scope->isAdmin($user)) {
            return Task::query();
        }

        $userId = (int) $user->id;

        return Task::query()->where(function (Builder $q) use ($user, $userId) {
            $q->where(fn(Builder $scoped) => $this->scope->applyToTasks($scoped, $user))
                ->orWhere('tasks.assigned_to', $userId)
                ->orWhere('tasks.created_by', $userId)
                ->orWhereHas('assignments', fn(Builder $a) => $a->where('user_id', $userId))
                ->orWhereHas('reviews', fn(Builder $r) => $r->where('reviewer_id', $userId));
        });
    }
}
