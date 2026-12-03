<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Pap;
use App\Models\PapActivity;
use App\Models\Task;
use App\Models\User;
use App\Services\IdGenerator;
use App\Services\PapScope;
use App\Services\WorkflowProgressService;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Global search (topbar box, GET /search?q=).
 *
 * 1. An exact control number opens the record straight away, when the user
 *    may open it:
 *      TSK-2026-0012        task      (Task::controlNumber)
 *      I-2026-11-0003       document  (O-… and D-… too; DOC-0004 fallback)
 *      PAP-T-001 / PAP-0004 PAP       (pap_code; PAP-#### fallback)
 *    The formats come from Settings > Numbering: IdGenerator::matches()
 *    reads any configured format back, and numbers stored under an older
 *    format still match exactly.
 *    Otherwise the search falls through to the grouped results, which are
 *    scoped, so a record the user cannot open never shows up.
 * 2. Grouped results, at most LIMIT per group, each with a "See all" link
 *    to the module's list page filtered per the link contract:
 *      Tasks       WorkflowProgressService::openableTasks   /tasks?search=
 *      Documents   Document::visibleTo                      /documents?classification=&search=
 *      PAPs        PapScope::paps                           /pap-management?search=
 *      Activities  PapActivity::visibleTo                   /activities?search=
 *      Users       administrators only                      /user-management?search=
 *    A group is left out when the user lacks the module's view permission
 *    (the route's can: middleware), so no result links to a 403.
 */
class SearchController extends Controller
{
    /** Shorter queries show a "type more" hint instead of searching. */
    public const MIN_LENGTH = 2;

    /** Longer queries are cut to this many characters. */
    public const MAX_LENGTH = 100;

    /** Rows shown per result group; "See all" links lead to the full list. */
    public const LIMIT = 10;

    /**
     * @param  WorkflowProgressService  $workflow  which tasks the user may open
     * @param  PapScope  $scope  which PAPs the user may see
     */
    public function __construct(
        private WorkflowProgressService $workflow,
        private PapScope $scope,
    ) {}

    /**
     * GET /search?q= (search.index, any signed-in user). Normalises the
     * query (whitespace collapsed, capped at MAX_LENGTH), redirects straight
     * to the record on an exact control number the user may open, and
     * otherwise renders the grouped results.
     */
    public function index(Request $request): View|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $raw = $request->query('q', '');
        $q = preg_replace('/\s+/u', ' ', trim(is_string($raw) ? $raw : ''));
        $q = mb_substr($q, 0, self::MAX_LENGTH);

        $data = [
            'q' => $q,
            'tooShort' => $q !== '' && mb_strlen($q) < self::MIN_LENGTH,
            'groups' => [],
            'total' => 0,
        ];

        if (mb_strlen($q) < self::MIN_LENGTH) {
            return view('search.index', $data);
        }

        if ($url = $this->exactMatchUrl($q, $user)) {
            return redirect()->to($url);
        }

        $like = '%'.self::escapeLike($q).'%';

        // array_filter drops groups that returned null (no permission or
        // no hits), so the page only lists groups with results.
        $groups = array_filter([
            'tasks' => $this->tasks($user, $q, $like),
            'documents' => $this->documents($user, $q, $like),
            'paps' => $this->paps($user, $q, $like),
            'activities' => $this->activities($user, $q, $like),
            'users' => $this->users($user, $q, $like),
        ]);

        $data['groups'] = $groups;
        $data['total'] = array_sum(array_column($groups, 'total'));

        return view('search.index', $data);
    }

    /* ------------------------------------------------------------------
     | Exact control numbers
     * ------------------------------------------------------------------ */

    /**
     * URL of the task, document or PAP whose control number is exactly $q,
     * when the user may open it; null otherwise (including when the number
     * exists but is out of the user's reach, so search falls through to the
     * scoped groups). A PAP code that matches more than one PAP is left to
     * the groups too.
     */
    private function exactMatchUrl(string $q, User $user): ?string
    {
        $code = strtoupper($q);

        // Control numbers never contain spaces; titles are left to the groups.
        if (! preg_match('/\s/', $code)) {
            // Task: the stored number in any format set in Settings >
            // Numbering (IdGenerator::parse; leading zeros optional).
            if ($taskIds = Task::idsMatchingCode($code)) {
                $task = Task::with(['pap.division', 'reviews', 'assignments'])->whereKey($taskIds)->get()
                    ->first(fn (Task $task) => $this->workflow->canOpenTask($user, $task));

                return $task ? route('tasks.show', $task) : null;
            }

            // Document: I-2026-11-0003, O-…, D-… (or the configured format);
            // DOC-0004 for rows without a code.
            $document = Document::whereIn('document_code', IdGenerator::codesFor($code, array_values(IdGenerator::DOCUMENT_ENTITIES)))->first();

            if (! $document && preg_match('/^DOC-0*(\d+)$/', $code, $m)) {
                $document = Document::whereKey((int) $m[1])->whereNull('document_code')->first();
            }

            if ($document) {
                return $user->can('view', $document) ? route('documents.show', $document) : null;
            }
        }

        // PAP: the stored pap_code, or PAP-0004 for rows without one.
        if ($user->can('paps.view')) {
            $paps = Pap::whereIn(DB::raw('UPPER(pap_code)'), IdGenerator::codesFor($code, [IdGenerator::PAP]))->limit(2)->get();

            if ($paps->isEmpty() && preg_match('/^PAP-0*(\d+)$/', $code, $m)) {
                $paps = Pap::whereKey((int) $m[1])
                    ->where(fn (Builder $q) => $q->whereNull('pap_code')->orWhere('pap_code', ''))
                    ->get();
            }

            if ($paps->count() === 1 && $this->scope->canView($user, $paps->first())) {
                return route('paps.show', $paps->first());
            }
        }

        return null;
    }

    /* ------------------------------------------------------------------
     | Groups
     * ------------------------------------------------------------------ */

    /**
     * Tasks group: openable tasks (WorkflowProgressService::openableTasks)
     * whose title or task code matches, or whose control number / id is $q.
     * Newest-updated first.
     *
     * @return array{total: int, items: \Illuminate\Support\Collection<int, Task>, links: array<int, array{label: string, href: string}>}|null null when nothing matches
     */
    private function tasks(User $user, string $q, string $like): ?array
    {
        $query = $this->workflow->openableTasks($user, Task::query())
            ->where(function (Builder $w) use ($q, $like) {
                self::whereLike($w, 'tasks.title', $like);
                self::whereLike($w, 'tasks.task_code', $like, 'or');

                // A control number in any configured format (Settings >
                // Numbering) or a bare id ("#12", "12"), as on /tasks.
                if ($ids = Task::idsMatchingCode($q)) {
                    $w->orWhereIn('tasks.id', $ids);
                }

                if (preg_match('/^#?(\d+)$/', $q, $m)) {
                    $w->orWhere('tasks.id', (int) $m[1]);
                }
            });

        $total = (clone $query)->count();

        if ($total === 0) {
            return null;
        }

        return [
            'total' => $total,
            'items' => $query->with(['status:id,name', 'pap:id,pap_code,name', 'assignee:id,name'])
                ->latest('tasks.updated_at')
                ->limit(self::LIMIT)
                ->get(),
            'links' => [[
                'label' => "See all {$total} ".str('task')->plural($total),
                'href' => route('tasks.index', ['search' => $q]),
            ]],
        ];
    }

    /**
     * Documents group (needs documents.view): logbook documents visible to
     * the user (Document::visibleTo) matching subject, title, document code
     * or document number. Counts are split by classification so each "See
     * all" link opens the matching logbook tab.
     *
     * @return array{total: int, items: \Illuminate\Support\Collection<int, Document>, links: array<int, array{label: string, href: string}>}|null null without permission or matches
     */
    private function documents(User $user, string $q, string $like): ?array
    {
        if (! $user->can('documents.view')) {
            return null;
        }

        $query = Document::query()
            ->visibleTo($user)
            ->where(function (Builder $w) use ($like) {
                foreach (['documents.subject', 'documents.title', 'documents.document_code', 'documents.document_number'] as $column) {
                    self::whereLike($w, $column, $like, 'or');
                }
            });

        $byClassification = (clone $query)
            ->selectRaw('classification, COUNT(*) as aggregate')
            ->groupBy('classification')
            ->pluck('aggregate', 'classification')
            ->map(fn ($count) => (int) $count);

        $total = $byClassification->sum();

        if ($total === 0) {
            return null;
        }

        $links = [];

        foreach (Document::CLASSIFICATIONS as $classification) {
            $count = (int) ($byClassification[$classification] ?? 0);

            if ($count > 0) {
                $links[] = [
                    'label' => "See all {$count} ".strtolower($classification),
                    'href' => route('documents.index', ['classification' => $classification, 'search' => $q]),
                ];
            }
        }

        return [
            'total' => $total,
            'items' => $query->latest('documents.updated_at')->limit(self::LIMIT)->get(),
            'links' => $links,
        ];
    }

    /**
     * PAPs group (needs paps.view): PAPs in the user's PapScope matching
     * PAP code or name, ordered by code.
     *
     * @return array{total: int, items: \Illuminate\Support\Collection<int, Pap>, links: array<int, array{label: string, href: string}>}|null null without permission or matches
     */
    private function paps(User $user, string $q, string $like): ?array
    {
        if (! $user->can('paps.view')) {
            return null;
        }

        $query = $this->scope->paps($user)
            ->where(function (Builder $w) use ($like) {
                self::whereLike($w, 'paps.pap_code', $like);
                self::whereLike($w, 'paps.name', $like, 'or');
            });

        $total = (clone $query)->count();

        if ($total === 0) {
            return null;
        }

        return [
            'total' => $total,
            'items' => $query->with(['division:id,name', 'status:id,name'])
                ->orderBy('paps.pap_code')
                ->limit(self::LIMIT)
                ->get(),
            'links' => [[
                'label' => "See all {$total} ".str('PAP')->plural($total),
                'href' => route('paps.index', ['search' => $q]),
            ]],
        ];
    }

    /**
     * Activities group (needs activities.view): activities visible to the
     * user (PapActivity::visibleTo) matching title or location, latest start
     * date first.
     *
     * @return array{total: int, items: \Illuminate\Support\Collection<int, PapActivity>, links: array<int, array{label: string, href: string}>}|null null without permission or matches
     */
    private function activities(User $user, string $q, string $like): ?array
    {
        if (! $user->can('activities.view')) {
            return null;
        }

        $query = PapActivity::query()
            ->visibleTo($user)
            ->where(function (Builder $w) use ($like) {
                self::whereLike($w, 'pap_activities.title', $like);
                self::whereLike($w, 'pap_activities.location', $like, 'or');
            });

        $total = (clone $query)->count();

        if ($total === 0) {
            return null;
        }

        return [
            'total' => $total,
            'items' => $query->with(['pap:id,pap_code,name', 'tasks.status'])
                ->orderByDesc('pap_activities.start_date')
                ->limit(self::LIMIT)
                ->get(),
            'links' => [[
                'label' => "See all {$total} ".str('activity')->plural($total),
                'href' => route('activities.index', ['search' => $q]),
            ]],
        ];
    }

    /**
     * Users group: administrators (PapScope level "all") with
     * user-management.view only, matching name, email or employee number.
     *
     * @return array{total: int, items: \Illuminate\Support\Collection<int, User>, links: array<int, array{label: string, href: string}>}|null null without access or matches
     */
    private function users(User $user, string $q, string $like): ?array
    {
        if (! $this->scope->isAdmin($user) || ! $user->can('user-management.view')) {
            return null;
        }

        $query = User::query()->where(function (Builder $w) use ($like) {
            self::whereLike($w, 'users.name', $like);
            self::whereLike($w, 'users.email', $like, 'or');
            self::whereLike($w, 'users.employee_no', $like, 'or');
        });

        $total = (clone $query)->count();

        if ($total === 0) {
            return null;
        }

        return [
            'total' => $total,
            'items' => $query->with(['roles:id,name', 'organizationalUnit:id,name', 'division:id,name', 'office:id,name'])
                ->orderBy('users.name')
                ->limit(self::LIMIT)
                ->get(),
            'links' => [[
                'label' => "See all {$total} ".str('user')->plural($total),
                'href' => route('users.index', ['search' => $q]),
            ]],
        ];
    }

    /* ------------------------------------------------------------------
     | LIKE helpers
     * ------------------------------------------------------------------ */

    /**
     * Escape LIKE wildcards so "50%" or "a_b" match literally. Kept for
     * existing callers; the rule lives in App\Support\Like ("!" escape).
     */
    public static function escapeLike(string $value): string
    {
        return Like::escape($value);
    }

    /**
     * Add "{column} LIKE ? ESCAPE '!'" through App\Support\Like. $column
     * must come from code, never from input.
     *
     * @param  string  $like  an already escaped pattern (with % wildcards)
     * @param  'and'|'or'  $boolean
     */
    private static function whereLike(Builder $query, string $column, string $like, string $boolean = 'and'): void
    {
        Like::where($query, $column, $like, $boolean);
    }
}
