<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Office;
use App\Models\Pap;
use App\Models\Task;
use App\Models\User;
use App\Services\Impersonation;
use App\Services\PapScope;
use App\Services\WorkflowProgressService;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Live search for searchable dropdowns (public/js/select.js):
 *
 *   <select name="assigned_to" data-remote="{{ route('lookup.users') }}">
 *
 * Every endpoint takes ?q= (what was typed, matched literally through
 * App\Support\Like) and returns at most LIMIT rows:
 *
 *   {"results": [{"id": 12, "text": "Jamal Usman", "sub": "Assessment Section"}]}
 *
 * Each list is limited to what the signed-in user may already see on the
 * matching page: PAPs through PapScope, tasks through
 * WorkflowProgressService::openableTasks, documents through
 * Document::visibleTo. Routes are behind auth + throttle (routes/web.php).
 */
class LookupController extends Controller
{
    /** Most rows one lookup returns. */
    public const LIMIT = 20;

    /**
     * PapScope limits PAP results; WorkflowProgressService limits task
     * results to tasks the viewer may open.
     */
    public function __construct(
        private PapScope $scope,
        private WorkflowProgressService $workflow,
    ) {}

    /**
     * Active accounts, for assignee / reviewer pickers. Open to people who
     * can assign work (tasks.create / tasks.update), manage accounts
     * (user-management.view) or view workflow templates; see
     * canLookupUsers(). GET lookup.users; matches name and employee number
     * (plus email for account managers). "sub" is position and Section or
     * Division.
     */
    public function users(Request $request): JsonResponse
    {
        $viewer = $request->user();

        // The Act-as picker has its own, stricter rules and result set.
        if ($request->boolean('impersonatable')) {
            return $this->impersonatableUsers($request);
        }

        abort_unless(self::canLookupUsers($viewer), 403);

        $columns = ['users.name', 'users.employee_no'];

        // Email addresses are matched only for people who manage accounts.
        if ($viewer->can('user-management.view')) {
            $columns[] = 'users.email';
        }

        $users = Like::whereAny(User::query(), $columns, $request->query('q'))
            ->where('users.is_active', true)
            ->with(['organizationalUnit:id,name', 'division:id,name', 'position:id,title'])
            ->orderBy('users.name')
            ->limit(self::LIMIT)
            ->get(['users.id', 'users.name', 'users.organizational_unit_id', 'users.division_id', 'users.position_id']);

        return $this->respond($users->map(fn (User $user) => [
            'id' => $user->id,
            'text' => $user->name,
            'sub' => collect([
                $user->position?->title,
                $user->organizationalUnit?->name ?? $user->division?->name,
            ])->filter()->implode(' · ') ?: null,
        ]));
    }

    /**
     * ?impersonatable=1: the "Act as…" picker (partials/act-as-dialog). Only
     * for administrators holding users.impersonate, and only the accounts
     * they may act as (Impersonation::eligibleTargets: active, not
     * themselves, never an administrator). ?role={id} narrows to one role.
     * "sub" starts with the person's main role, e.g. "Staff · Revenue
     * Operations Division".
     */
    private function impersonatableUsers(Request $request): JsonResponse
    {
        $viewer = $request->user();

        // While acting, the signed-in account is the borrowed one, which must
        // never be able to list accounts to act as.
        abort_unless(Impersonation::canImpersonate($viewer) && ! Impersonation::isActive(), 403);

        $query = Like::whereAny(
            Impersonation::eligibleTargets($viewer),
            ['users.name', 'users.employee_no', 'users.email'],
            $request->query('q'),
        );

        $role = $request->query('role');

        if (is_string($role) && ctype_digit($role)) {
            $query->whereHas('roles', fn (Builder $r) => $r->where('roles.id', (int) $role));
        }

        $users = $query
            ->with(['roles:id,name', 'division:id,name', 'organizationalUnit:id,name'])
            ->orderBy('users.name')
            ->limit(self::LIMIT)
            ->get(['users.id', 'users.name', 'users.division_id', 'users.organizational_unit_id']);

        return $this->respond($users->map(fn (User $user) => [
            'id' => $user->id,
            'text' => $user->name,
            'sub' => collect([
                Impersonation::roleLabel($user),
                $user->division?->name ?? $user->organizationalUnit?->name,
            ])->filter()->implode(' · '),
        ]));
    }

    /**
     * Who may search accounts through lookup.users. Pages use it to decide
     * between a live-search picker and a full list.
     */
    public static function canLookupUsers(User $viewer): bool
    {
        return $viewer->can('tasks.create')
            || $viewer->can('tasks.update')
            || $viewer->can('user-management.view')
            || $viewer->can('workflow-templates.view');
    }

    /**
     * PAPs the user can see (PapScope), by code or name. GET lookup.paps,
     * requires paps.view. "sub" is the PAP's Division.
     */
    public function paps(Request $request): JsonResponse
    {
        $viewer = $request->user();

        abort_unless($viewer->can('paps.view'), 403);

        $paps = Like::whereAny($this->scope->paps($viewer), ['paps.pap_code', 'paps.name'], $request->query('q'))
            ->with('division:id,name')
            ->orderBy('paps.pap_code')
            ->orderBy('paps.name')
            ->limit(self::LIMIT)
            ->get();

        return $this->respond($paps->map(fn (Pap $pap) => [
            'id' => $pap->id,
            'text' => trim($pap->controlNumber().' — '.$pap->name),
            'sub' => $pap->division?->name,
        ]));
    }

    /**
     * Tasks the user can open, by title or control number (TSK-2026-0012, #12, 12).
     * GET lookup.tasks, requires tasks.view; scoped through
     * WorkflowProgressService::openableTasks. Most recently updated first;
     * "sub" is status and PAP code (or "General task").
     */
    public function tasks(Request $request): JsonResponse
    {
        $viewer = $request->user();

        abort_unless($viewer->can('tasks.view'), 403);

        $term = Like::term($request->query('q'));

        $query = $this->workflow->openableTasks($viewer, Task::query());

        if ($term !== '') {
            $query->where(function (Builder $w) use ($term) {
                Like::where($w, 'tasks.title', Like::contains($term));

                Like::where($w, 'tasks.task_code', Like::contains($term), 'or');

                // A control number in any format set in Settings > Numbering, "#12" or "12".
                if ($ids = Task::idsMatchingCode($term)) {
                    $w->orWhereIn('tasks.id', $ids);
                }

                if (preg_match('/^#?(\d+)$/', $term, $m)) {
                    $w->orWhere('tasks.id', (int) $m[1]);
                }
            });
        }

        $tasks = $query->with(['status:id,name', 'pap:id,pap_code,name'])
            ->latest('tasks.updated_at')
            ->limit(self::LIMIT)
            ->get();

        return $this->respond($tasks->map(fn (Task $task) => [
            'id' => $task->id,
            'text' => $task->controlNumber().' — '.$task->title,
            'sub' => collect([$task->status?->name, $task->pap?->pap_code ?? ($task->isGeneral() ? 'General task' : null)])->filter()->implode(' · ') ?: null,
        ]));
    }

    /**
     * Documents the user can see (Document::visibleTo), by subject, title or number.
     * GET lookup.documents, requires DocumentPolicy::viewAny. Most recently
     * updated first; "sub" is the classification.
     */
    public function documents(Request $request): JsonResponse
    {
        $viewer = $request->user();

        abort_unless($viewer->can('viewAny', Document::class), 403);

        $documents = Like::whereAny(
            Document::query()->visibleTo($viewer),
            ['documents.subject', 'documents.title', 'documents.document_code', 'documents.document_number'],
            $request->query('q'),
        )
            ->latest('documents.updated_at')
            ->limit(self::LIMIT)
            ->get();

        return $this->respond($documents->map(fn (Document $document) => [
            'id' => $document->id,
            'text' => $document->controlNumber().' — '.($document->subject ?: $document->title ?: 'Untitled'),
            'sub' => $document->classification,
        ]));
    }

    /**
     * Active sectors (offices), for routing and assignment pickers.
     * GET lookup.offices; open to anyone who can view organization
     * management, user management or documents. Matches code or name.
     */
    public function offices(Request $request): JsonResponse
    {
        $viewer = $request->user();

        abort_unless(
            $viewer->can('organization-management.view')
            || $viewer->can('user-management.view')
            || $viewer->can('documents.view'),
            403,
        );

        $offices = Like::whereAny(Office::query(), ['offices.code', 'offices.name'], $request->query('q'))
            ->where('offices.is_active', true)
            ->orderBy('offices.name')
            ->limit(self::LIMIT)
            ->get(['offices.id', 'offices.code', 'offices.name']);

        return $this->respond($offices->map(fn (Office $office) => [
            'id' => $office->id,
            'text' => $office->name,
            'sub' => $office->code,
        ]));
    }

    /**
     * Wrap rows in the {"results": [...]} shape select.js expects. Marked
     * no-store so per-user results are never cached by the browser or a proxy.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function respond($rows): JsonResponse
    {
        return response()->json(['results' => $rows->values()->all()])
            ->header('Cache-Control', 'no-store, private');
    }
}
