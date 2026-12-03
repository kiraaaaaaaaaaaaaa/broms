<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\PersonalTodo;
use App\Models\Task;
use App\Models\User;
use App\Policies\PersonalTodoPolicy;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * "My Work": a private workspace with personal to-dos, a board and notes,
 * shown next to the user's official tasks.
 *
 * Personal items never change the official record. Official tasks can only
 * make the moves the workflow already allows (Pending -> In Progress through
 * TaskController::startTask; For Review through the task page's submit form).
 *
 * Open to every signed-in user (routes/web.php, my-work.*). Personal items
 * live in personal_todos (PersonalTodo, soft-deleted) and are owner-only
 * through PersonalTodoPolicy, called directly so the administrators'
 * Gate::before bypass does not apply. Actions answer JSON for
 * public/js/my-work.js and fall back to redirects for no-JS forms.
 * workspaceData() also feeds the staff dashboard (DashboardController).
 */
class MyWorkController extends Controller
{
    /** Workspace tabs: to-do list, board, notes. */
    public const VIEWS = ['todo', 'board', 'notes'];

    /** Session key remembering the last tab the user chose. */
    private const SESSION_VIEW_KEY = 'my_work.view';

    /** Board columns, in display order: key => label. */
    public const COLUMNS = [
        'open' => 'Pending',
        'in_progress' => 'In Progress',
        'for_review' => 'For Review',
        'for_revision' => 'For Revision',
        'done' => 'Done',
    ];

    /** Official task status name => board column key. */
    private const STATUS_TO_COLUMN = [
        'Pending' => 'open',
        'In Progress' => 'in_progress',
        'For Review' => 'for_review',
        'For Revision' => 'for_revision',
        'Completed' => 'done',
    ];

    // ------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------

    /**
     * The My Work page (GET my-work.index) for the signed-in user. With the
     * X-My-Work-Partial header (sent by my-work.js) only the workspace
     * partial is rendered; otherwise the full my-work.index view.
     */
    public function index(Request $request)
    {
        $data = self::workspaceData($request->user(), $request);

        // The client re-fetches only the workspace region after a change.
        if ($request->header('X-My-Work-Partial')) {
            return response()->view('my-work.partials.workspace', ['mw' => $data]);
        }

        return view('my-work.index', ['mw' => $data]);
    }

    /**
     * Remember the chosen tab (todo / board / notes) in the session
     * (PATCH my-work.view). Returns JSON or a redirect back.
     */
    public function updateView(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'view' => ['required', Rule::in(self::VIEWS)],
        ]);

        $request->session()->put(self::SESSION_VIEW_KEY, $validated['view']);

        return $this->respond($request, ['view' => $validated['view']]);
    }

    // ------------------------------------------------------------------
    // Personal items
    // ------------------------------------------------------------------

    /**
     * Create a personal to-do or note for the signed-in user
     * (POST my-work.items.store), optionally linked to one of their tasks or
     * a document they can see. Inserts into personal_todos at position 0 of
     * its column. Returns the item as JSON (201) or a redirect back.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'type' => ['nullable', Rule::in(PersonalTodo::TYPES)],
            'body' => ['required', 'string', 'max:500'],
            'due_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(PersonalTodo::STATUSES)],
            'color' => ['nullable', Rule::in(PersonalTodo::COLORS)],
            'task_id' => ['nullable', 'integer', $this->linkableTaskRule($user)],
            'document_id' => ['nullable', 'integer', $this->linkableDocumentRule($user)],
        ]);

        $type = $validated['type'] ?? 'todo';
        $status = $validated['status'] ?? 'open';

        $item = DB::transaction(function () use ($user, $validated, $type, $status) {
            // New items go to the top of their column / grid.
            PersonalTodo::forUser($user->id)
                ->where('type', $type)
                ->where('status', $status)
                ->increment('position');

            return PersonalTodo::create([
                'user_id' => $user->id,
                'type' => $type,
                'body' => trim($validated['body']),
                'due_date' => $validated['due_date'] ?? null,
                'status' => $status,
                // Only notes have a colour; to-dos ignore any colour sent.
                'color' => $type === 'note' ? ($validated['color'] ?? 'manila') : null,
                'position' => 0,
                'task_id' => $validated['task_id'] ?? null,
                'document_id' => $validated['document_id'] ?? null,
                'done_at' => $status === 'done' ? now() : null,
            ]);
        });

        return $this->respond(
            $request,
            ['item' => $this->itemPayload($item)],
            $type === 'note' ? 'Note added.' : 'To-do added.',
            Response::HTTP_CREATED
        );
    }

    /**
     * Edit a personal item (PATCH my-work.items.update; owner only). Every
     * field is optional ("sometimes"), so inline edits send only what
     * changed. Status is not changed here (see toggle() and reorder()).
     * Returns the refreshed item as JSON or a redirect back.
     */
    public function update(Request $request, PersonalTodo $item): JsonResponse|RedirectResponse
    {
        $user = $request->user();

        $this->authorizeOwner($user, $item, 'update');

        $validated = $request->validate([
            'body' => ['sometimes', 'required', 'string', 'max:500'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'color' => ['sometimes', 'nullable', Rule::in(PersonalTodo::COLORS)],
            'pinned' => ['sometimes', 'boolean'],
            'task_id' => ['sometimes', 'nullable', 'integer', $this->linkableTaskRule($user, $item->task_id)],
            'document_id' => ['sometimes', 'nullable', 'integer', $this->linkableDocumentRule($user, $item->document_id)],
        ]);

        if (array_key_exists('body', $validated)) {
            $validated['body'] = trim($validated['body']);
        }

        $item->fill($validated)->save();

        return $this->respond($request, ['item' => $this->itemPayload($item->fresh(['task', 'document']))], 'Saved.');
    }

    /**
     * Tick or untick a personal item (PATCH my-work.items.toggle; owner
     * only). Unticking sends it back to "open" whatever column it was in
     * before; done_at records when it was ticked. Returns JSON or a redirect.
     */
    public function toggle(Request $request, PersonalTodo $item): JsonResponse|RedirectResponse
    {
        $this->authorizeOwner($request->user(), $item, 'update');

        if ($item->isDone()) {
            $item->status = 'open';
            $item->done_at = null;
        } else {
            $item->status = 'done';
            $item->done_at = now();
        }

        $item->save();

        return $this->respond(
            $request,
            ['item' => $this->itemPayload($item)],
            $item->isDone() ? 'Marked done.' : 'Marked not done.'
        );
    }

    /**
     * Save the order of personal items. Optional "status" moves all given
     * items into that board column (personal cards move freely).
     *
     * POST my-work.reorder; every id must exist and belong to the user, or
     * nothing is saved (404 / 403). The array order becomes each item's
     * position, written in one transaction.
     */
    public function reorder(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
            'status' => ['nullable', Rule::in(PersonalTodo::STATUSES)],
        ]);

        $ids = array_map('intval', $validated['ids']);

        $items = PersonalTodo::whereIn('id', $ids)->get()->keyBy('id');

        if ($items->count() !== count($ids)) {
            abort(404);
        }

        // Policy called directly (not via Gate), as in authorizeOwner().
        $policy = new PersonalTodoPolicy();
        foreach ($items as $item) {
            abort_unless($policy->update($user, $item), 403);
        }

        DB::transaction(function () use ($ids, $items, $validated) {
            foreach ($ids as $position => $id) {
                $item = $items[$id];
                $item->position = $position;

                if (! empty($validated['status']) && $item->status !== $validated['status']) {
                    $item->status = $validated['status'];
                    $item->done_at = $validated['status'] === 'done' ? now() : null;
                }

                $item->save();
            }
        });

        return $this->respond($request, ['ids' => $ids, 'status' => $validated['status'] ?? null], 'Order saved.');
    }

    /**
     * Soft-delete a personal item (DELETE my-work.items.destroy; owner only).
     * The response carries a restore_url so the page can offer Undo.
     */
    public function destroy(Request $request, PersonalTodo $item): JsonResponse|RedirectResponse
    {
        $this->authorizeOwner($request->user(), $item, 'delete');

        $item->delete();

        return $this->respond(
            $request,
            ['id' => $item->id, 'restore_url' => route('my-work.items.restore', $item->id)],
            $item->isNote() ? 'Note deleted.' : 'To-do deleted.'
        );
    }

    /**
     * Undo a delete (POST my-work.items.restore; owner only). Takes a raw id
     * because route-model binding would not find a soft-deleted row.
     * Restoring an item that is not deleted is a harmless no-op.
     */
    public function restore(Request $request, int $item): JsonResponse|RedirectResponse
    {
        $model = PersonalTodo::withTrashed()->findOrFail($item);

        $this->authorizeOwner($request->user(), $model, 'restore');

        if ($model->trashed()) {
            $model->restore();
        }

        return $this->respond($request, ['item' => $this->itemPayload($model)], 'Restored.');
    }

    // ------------------------------------------------------------------
    // Official task moves (board drag / "Move to" menu)
    // ------------------------------------------------------------------

    /**
     * A board drag or "Move to" choice on an official task
     * (POST my-work.tasks.move; only people the task is assigned to).
     * Pending -> In Progress is carried out through TaskController::startTask;
     * a move to For Review answers with the task page URL to open, because
     * submitting needs remarks; every other move is refused with a reason.
     *
     * @return JsonResponse {ok, action: none|moved|open, ...}, 422 {ok: false, message}
     *                      for a refused move, a standard 422 validation error for a bad
     *                      "to", or 403 when the task is not assigned to the user
     */
    public function moveTask(Request $request, Task $task): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'to' => ['required', Rule::in(array_keys(self::COLUMNS))],
        ]);

        abort_unless(self::isAssignedTo($task, $user), 403, 'This task is not assigned to you.');

        $task->loadMissing('status');
        $from = $task->status?->name;
        $to = $validated['to'];
        $fromColumn = self::STATUS_TO_COLUMN[$from] ?? null;

        if ($fromColumn === $to) {
            return response()->json(['ok' => true, 'action' => 'none', 'status' => $from]);
        }

        // Pending -> In Progress: reuse TaskController::startTask exactly.
        if ($to === 'in_progress' && $from === 'Pending') {
            // startTask() aborts with 403 for anyone not in task_assignments
            // (being only tasks.assigned_to is not enough); answer with a
            // board message instead.
            if (! $task->assignments()->where('user_id', $user->id)->exists()) {
                return $this->moveRefused('Only personnel listed on the task assignment can start it. Open the task to ask for reassignment.');
            }

            app(TaskController::class)->startTask($task);

            // startTask flashes a message for the next page load; the board
            // shows its own confirmation instead.
            $request->session()->forget(['success', 'error']);

            $task->refresh()->load('status');

            if ($task->status?->name !== 'In Progress') {
                return $this->moveRefused('The task could not be started. Open the task and use Start Task.');
            }

            return response()->json([
                'ok' => true,
                'action' => 'moved',
                'status' => 'In Progress',
                'column' => 'in_progress',
                'message' => self::taskControlNo($task) . ' started. Status is now In Progress.',
            ]);
        }

        // Submitting for review needs remarks and the forwarding group, which
        // live on the task page.
        if ($to === 'for_review' && in_array($from, ['In Progress', 'For Revision'], true)) {
            return response()->json([
                'ok' => true,
                'action' => 'open',
                'url' => route('tasks.show', $task->id) . ($from === 'For Revision' ? '#resubmit' : '#forwarding'),
                'message' => $from === 'For Revision'
                    ? 'Resubmitting needs remarks. Opening the task page.'
                    : 'Submitting for review needs forwarding remarks. Opening the task page.',
            ]);
        }

        return $this->moveRefused(self::moveRefusalReason($from, $to));
    }

    // ------------------------------------------------------------------
    // Data for the workspace partial (also used by dashboards/staff)
    // ------------------------------------------------------------------

    /**
     * Everything the My Work workspace partial renders for $user: the active
     * tab, official tasks assigned to them (directly or through
     * task_assignments, Cancelled excluded, Completed only for 30 days, at
     * most 200), personal to-dos and notes, the to-do groups by due date,
     * the board columns, the top-strip counts, the user's org context and
     * the link-picker options. Used by index() and the staff dashboard.
     * Also stores ?view= in the session when given.
     *
     * @return array<string, mixed> passed to the views as $mw
     */
    public static function workspaceData(User $user, ?Request $request = null): array
    {
        $request ??= request();
        $today = Carbon::today();
        $endOfWeek = $today->copy()->endOfWeek();

        // View preference: ?view= (no-JS links) wins and is remembered.
        $view = $request->query('view');
        if (in_array($view, self::VIEWS, true)) {
            $request->session()->put(self::SESSION_VIEW_KEY, $view);
        } else {
            $view = $request->session()->get(self::SESSION_VIEW_KEY, 'todo');
            $view = in_array($view, self::VIEWS, true) ? $view : 'todo';
        }

        // Official tasks assigned to me (directly or through task_assignments).
        $tasks = Task::query()
            ->with(['status', 'pap', 'taskType', 'reviews.reviewer'])
            ->where(function ($query) use ($user) {
                $query->where('assigned_to', $user->id)
                    ->orWhereHas('assignments', fn ($q) => $q->where('user_id', $user->id));
            })
            ->whereHas('status', fn ($q) => $q->where('name', '!=', 'Cancelled'))
            ->where(function ($query) use ($today) {
                // Completed tasks only for the last 30 days (Done column).
                $query->whereHas('status', fn ($q) => $q->where('name', '!=', 'Completed'))
                    ->orWhere('updated_at', '>=', $today->copy()->subDays(30));
            })
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->limit(200)
            ->get();

        // Only work the user can act on goes into the dated groups and the
        // overdue / due-this-week counts. For Review waits on reviewers and
        // On Hold waits on the task owner, so both are listed separately.
        $officialOpen = $tasks->filter(fn ($t) => ! in_array($t->status?->name, ['Completed', 'For Revision', 'For Review', 'On Hold'], true));
        $returned = $tasks->filter(fn ($t) => $t->status?->name === 'For Revision')->values();
        $withReviewers = $tasks->filter(fn ($t) => $t->status?->name === 'For Review')->values();
        $onHold = $tasks->filter(fn ($t) => $t->status?->name === 'On Hold')->values();

        // Task relations are for the link chip's canOpenTask() check.
        $items = PersonalTodo::forUser($user->id)
            ->with(['task.reviews', 'task.assignments', 'task.pap.division', 'document'])
            ->orderBy('position')
            ->orderByDesc('id')
            ->get();

        $todos = $items->where('type', 'todo')->values();
        $notes = $items->where('type', 'note')
            ->sortBy([['pinned', 'desc'], ['position', 'asc']])
            ->values();

        $openTodos = $todos->filter(fn ($i) => ! $i->isDone());
        $doneTodos = $todos->filter(fn ($i) => $i->isDone())->sortByDesc('done_at')->take(20)->values();

        // To-do groups (personal + official, by due date). Overdue items fall
        // into "today" so they stay at the top of the list.
        $groupOf = function (?Carbon $due) use ($today, $endOfWeek): string {
            if (! $due) {
                return 'none';
            }
            if ($due->lte($today)) {
                return 'today';
            }
            if ($due->lte($endOfWeek)) {
                return 'week';
            }

            return 'later';
        };

        $groups = ['today' => [], 'week' => [], 'later' => [], 'none' => []];

        foreach ($officialOpen as $task) {
            $groups[$groupOf($task->due_date)][] = ['kind' => 'task', 'model' => $task, 'sort' => $task->due_date?->timestamp ?? PHP_INT_MAX];
        }
        foreach ($openTodos as $todo) {
            $groups[$groupOf($todo->due_date)][] = ['kind' => 'todo', 'model' => $todo, 'sort' => $todo->due_date?->timestamp ?? PHP_INT_MAX];
        }
        foreach ($groups as $key => $rows) {
            // Stable: due date first, keep insertion order (official before personal) on ties.
            $groups[$key] = collect($rows)->sortBy('sort', SORT_NUMERIC)->values()->all();
        }

        // Board columns.
        $board = [];
        foreach (self::COLUMNS as $key => $label) {
            $board[$key] = ['label' => $label, 'tasks' => [], 'items' => []];
        }
        foreach ($tasks as $task) {
            $column = self::STATUS_TO_COLUMN[$task->status?->name] ?? null;
            if ($column) {
                $board[$column]['tasks'][] = $task;
            }
        }
        foreach ($todos as $todo) {
            // An unknown stored status shows under Pending rather than vanishing.
            $column = in_array($todo->status, PersonalTodo::STATUSES, true) ? $todo->status : 'open';
            $board[$column]['items'][] = $todo;
        }

        // Counts for the top strip.
        $isOverdue = fn ($due) => $due && $due->lt($today);
        $dueThisWeek = $officialOpen->filter(fn ($t) => $t->due_date && $t->due_date->betweenIncluded($today, $endOfWeek))->count()
            + $returned->filter(fn ($t) => $t->due_date && $t->due_date->betweenIncluded($today, $endOfWeek))->count()
            + $openTodos->filter(fn ($i) => $i->due_date && $i->due_date->betweenIncluded($today, $endOfWeek))->count();
        $overdue = $officialOpen->filter(fn ($t) => $isOverdue($t->due_date))->count()
            + $returned->filter(fn ($t) => $isOverdue($t->due_date))->count()
            + $openTodos->filter(fn ($i) => $isOverdue($i->due_date))->count();

        // Context line: FY + org.
        $user->loadMissing(['division', 'organizationalUnit', 'office']);
        $fiscalYear = FiscalYear::where('status', 'Active')->orderByDesc('year')->value('year');

        // Link targets for notes and to-dos.
        $linkTasks = $tasks->map(fn ($t) => [
            'id' => $t->id,
            'label' => self::taskControlNo($t) . ' · ' . str($t->title)->limit(48),
        ])->values();

        // A failure here only empties the document picker; it is reported
        // but must not break the whole workspace (or the staff dashboard).
        $linkDocuments = collect();
        try {
            $linkDocuments = Document::query()
                ->visibleTo($user)
                ->latest()
                ->limit(40)
                ->get(['id', 'title', 'document_code', 'document_number', 'classification'])
                ->map(fn ($d) => [
                    'id' => $d->id,
                    'label' => self::documentControlNo($d) . ' · ' . str($d->title)->limit(48),
                ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return [
            'user' => $user,
            'view' => $view,
            'today' => $today,
            'endOfWeek' => $endOfWeek,
            'fiscalYear' => $fiscalYear,
            'division' => $user->division?->name,
            'section' => $user->organizationalUnit?->name,
            'sector' => $user->office?->name,
            'returned' => $returned,
            'withReviewers' => $withReviewers,
            'onHold' => $onHold,
            'groups' => $groups,
            'doneTodos' => $doneTodos,
            'notes' => $notes,
            'board' => $board,
            'counts' => [
                'returned' => $returned->count(),
                'dueThisWeek' => $dueThisWeek,
                'overdue' => $overdue,
            ],
            'linkTasks' => $linkTasks,
            'linkDocuments' => $linkDocuments,
            'colors' => PersonalTodo::COLOR_LABELS,
            'columns' => self::COLUMNS,
        ];
    }

    // ------------------------------------------------------------------
    // Helpers (also used by the Blade partials)
    // ------------------------------------------------------------------

    /** Display control number for an official task, e.g. TSK-2026-0017. */
    public static function taskControlNo(Task $task): string
    {
        return $task->controlNumber();
    }

    /** Display control number for a document (registry code first). */
    public static function documentControlNo(Document $document): string
    {
        return $document->controlNumber();
    }

    /** Board column key for an official task status name, or null when it has none (e.g. On Hold). */
    public static function statusColumn(?string $statusName): ?string
    {
        return self::STATUS_TO_COLUMN[$statusName] ?? null;
    }

    /**
     * Whether $user is the task's main assignee or listed in
     * task_assignments. Runs a query unless they are the main assignee.
     */
    public static function isAssignedTo(Task $task, User $user): bool
    {
        return (int) $task->assigned_to === (int) $user->id
            || $task->assignments()->where('user_id', $user->id)->exists();
    }

    /** Short, specific due label: "Overdue 3 days", "Due today", "Due Thu, 19 Nov 2026". */
    public static function dueLabel(?Carbon $due): ?string
    {
        if (! $due) {
            return null;
        }

        $today = Carbon::today();
        $days = (int) $today->diffInDays($due, false);

        return match (true) {
            $days < -1 => 'Overdue ' . abs($days) . ' days',
            $days === -1 => 'Overdue 1 day',
            $days === 0 => 'Due today',
            $days === 1 => 'Due tomorrow',
            $days < 7 => 'Due ' . $due->format('D') . ', ' . $due->display(),
            default => 'Due ' . $due->display(),
        };
    }

    /**
     * Plain-language reason a board move of an official task is not allowed,
     * naming who can make that change instead. Checked in order: the current
     * status first, then the target column.
     */
    private static function moveRefusalReason(?string $from, string $to): string
    {
        $target = self::COLUMNS[$to] ?? $to;

        return match (true) {
            $from === 'On Hold' => 'This task is on hold. Only the task owner can resume it.',
            $from === 'Completed' => 'Completed tasks are closed. Their status cannot change here.',
            $to === 'done' => 'Only the last reviewer can complete an official task.',
            $to === 'for_revision' => 'Only a reviewer can return a task for revision.',
            $to === 'open' => 'A started task cannot go back to Pending.',
            $to === 'for_review' && $from === 'Pending' => 'Start the task first, then submit it for review.',
            $to === 'in_progress' && $from === 'For Review' => 'This task is with reviewers. It comes back to you only if it is returned.',
            $to === 'in_progress' && $from === 'For Revision' => 'Returned tasks go back to review with Resubmit on the task page.',
            default => 'An official task cannot move from ' . ($from ?? 'its status') . ' to ' . $target . ' here.',
        };
    }

    /**
     * Link targets are limited to what the Link picker offers: official tasks
     * assigned to the user and documents the user can see. Without this a
     * user could link any id and read its title back from the chip.
     * $current (the item's existing link) stays valid so the no-JS note form,
     * which resubmits every field, still saves after a task is reassigned.
     */
    private function linkableTaskRule(User $user, ?int $current = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($user, $current) {
            if ($value === null || $value === '' || ($current !== null && (int) $value === $current)) {
                return;
            }

            $allowed = Task::whereKey($value)
                ->where(function ($query) use ($user) {
                    $query->where('assigned_to', $user->id)
                        ->orWhereHas('assignments', fn ($q) => $q->where('user_id', $user->id));
                })
                ->exists();

            if (! $allowed) {
                $fail('You can only link tasks assigned to you.');
            }
        };
    }

    /**
     * Validation rule: a linked document must be one the user can see
     * (Document::visibleTo). The item's existing link stays valid, as in
     * linkableTaskRule().
     */
    private function linkableDocumentRule(User $user, ?int $current = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($user, $current) {
            if ($value === null || $value === '' || ($current !== null && (int) $value === $current)) {
                return;
            }

            if (! Document::query()->visibleTo($user)->whereKey($value)->exists()) {
                $fail('You can only link documents you can see.');
            }
        };
    }

    /** 422 JSON answer for a board move that is not allowed; the board shows $reason. */
    private function moveRefused(string $reason): JsonResponse
    {
        return response()->json(['ok' => false, 'message' => $reason], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Owner-only check. Calls the policy directly so the administrators'
     * Gate::before bypass does not open other people's private items.
     */
    private function authorizeOwner(User $user, PersonalTodo $item, string $ability): void
    {
        abort_unless((new PersonalTodoPolicy())->{$ability}($user, $item), 403, 'This item belongs to another user.');
    }

    /**
     * JSON shape of a personal item for my-work.js, with display control
     * numbers for its linked task and document.
     *
     * @return array<string, mixed>
     */
    private function itemPayload(PersonalTodo $item): array
    {
        return [
            'id' => $item->id,
            'type' => $item->type,
            'body' => $item->body,
            'due_date' => $item->due_date?->toDateString(),
            'status' => $item->status,
            'color' => $item->color,
            'pinned' => (bool) $item->pinned,
            'position' => $item->position,
            'task_id' => $item->task_id,
            'document_id' => $item->document_id,
            'task_control_no' => $item->task ? self::taskControlNo($item->task) : null,
            'document_control_no' => $item->document ? self::documentControlNo($item->document) : null,
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Answer a My Work action: JSON {ok, message, ...payload} for my-work.js,
     * or, for no-JS forms, a redirect back with the message (and any Undo
     * restore URL) flashed for the workspace toast.
     *
     * @param  array<string, mixed>  $payload
     */
    private function respond(Request $request, array $payload, ?string $message = null, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message] + $payload, $status);
        }

        $redirect = redirect()->back(fallback: route('my-work.index'));

        if (! empty($payload['restore_url'])) {
            $redirect->with('my_work_restore_url', $payload['restore_url']);
        }

        return $message ? $redirect->with('my_work_status', $message) : $redirect;
    }
}
