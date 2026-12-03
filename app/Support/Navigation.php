<?php

namespace App\Support;

use App\Http\Middleware\NotImpersonating;
use App\Models\Document;
use App\Models\TaskReview;
use App\Models\User;
use App\Services\Impersonation;
use App\Services\WorkflowProgressService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The sidebar, written down as data (components/sidebar.blade.php loops
 * over sections()).
 *
 * definition() lists sections (key, heading or null, items, optional
 * groups: sub-sections such as Settings > Setup) and items. Each item:
 *
 *   key       stable id (also used for tour targets)
 *   label     text shown in the sidebar
 *   title     optional tooltip (e.g. the old name of a renamed entry)
 *   route     named route; params optional
 *   icon      <x-icon concept="…">
 *   active    route patterns (request()->routeIs) or a closure
 *   current   optional closure giving the aria-current value when active
 *             (default "page")
 *   badge     optional ['key' => badges() key, 'tone' => danger|warning
 *             or closure(): string,
 *             'label' => closure(int $count): string, screen-reader text]
 *   tour      key the quick tour points at (data-tour="…")
 *   visible   closure(): bool. Data-dependent rules live here, and links
 *             to a route use canOpen() so a visible link never leads to a 403.
 *
 * Gate results, data checks and badge counts are memoised for the request
 * (the cache store is the database, so nothing is cached across requests).
 *
 * Built by App\View\Composers\ShellComposer (one instance per request, shared
 * with my-work/partials/tabs) and read by App\Support\TourSteps (tour
 * targets) and HelpController. Relies on Gate abilities (permission names
 * such as paps.view), WorkflowProgressService for review
 * and returned-task counts, and Impersonation to hide routes guarded by
 * NotImpersonating while an administrator is acting as another user.
 */
final class Navigation
{
    /** Request attribute that holds the badge counts for this request. */
    public const BADGES_ATTRIBUTE = 'bro360.nav_badges';

    /** @var array<string, bool> */
    private array $gates = [];

    /** @var array<string, bool|string> */
    private array $memo = [];

    /** @var array<int, array<string, mixed>>|null */
    private ?array $resolvedSections = null;

    /**
     * @param  User|null  $user  the signed-in user; null (guest) hides every
     *                           permission-based entry and leaves badges at 0
     * @param  Request  $request  used for routeIs() (active item) and to hold
     *                            the per-request badge counts
     */
    public function __construct(
        private readonly ?User $user,
        private readonly Request $request,
    ) {}

    /* ------------------------------------------------------------------
     | Access rules
     * ------------------------------------------------------------------ */

    /** Gate check, memoised (each check can cost a query). */
    public function allows(string $ability): bool
    {
        if (! $this->user) {
            return false;
        }

        return $this->gates[$ability] ??= Gate::forUser($this->user)->allows($ability);
    }

    /**
     * True only when the named route exists, the user passes $ability (the
     * module's own permission) and every `can:` middleware on the route.
     */
    public function canOpen(string $routeName, ?string $ability = null): bool
    {
        if (! Route::has($routeName)) {
            return false;
        }

        $abilities = $ability ? [$ability] : [];
        $middlewares = Route::getRoutes()->getByName($routeName)->gatherMiddleware();

        // Turned off while acting as another user (NotImpersonating).
        if (in_array(NotImpersonating::ALIAS, $middlewares, true) && Impersonation::isActive()) {
            return false;
        }

        // Only argument-free `can:ability` middleware is checked here. A
        // `can:ability,model` check needs the bound route model, which a
        // sidebar link does not have, so it is left to the page itself.
        foreach ($middlewares as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:') && ! str_contains($middleware, ',')) {
                $abilities[] = substr($middleware, 4);
            }
        }

        foreach (array_unique($abilities) as $check) {
            if (! $this->allows($check)) {
                return false;
            }
        }

        return true;
    }

    /** Staff and users without a ranked role: My Work is their dashboard. */
    public function isStaffHome(): bool
    {
        return $this->memo['staff_home'] ??= ! $this->user || $this->user->isStaffHome();
    }

    /**
     * My Work "Assigned to me" tab (formerly My Tasks): any role that works
     * on tasks, or anyone holding an assignment.
     */
    public function showsMyTasks(): bool
    {
        return $this->memo['my_tasks'] ??= Route::has('my-work.tasks') && $this->user
            && ($this->allows('tasks.view')
                || DB::table('task_assignments')->where('user_id', $this->user->id)->exists());
    }

    /**
     * My Work "Waiting for my review" tab (formerly the Action Center):
     * anyone who can review, or anyone a workflow has named as a reviewer.
     */
    public function showsActionCenter(): bool
    {
        return $this->memo['action_center'] ??= $this->canOpen('my-work.reviews', 'tasks.review')
            || ($this->user && TaskReview::where('reviewer_id', $this->user->id)->exists());
    }

    /** Whether the Documents entry (and its overdue badge) is shown: documents.view plus the route's own gates. */
    public function showsDocuments(): bool
    {
        return $this->memo['documents'] ??= $this->canOpen('documents.index', 'documents.view');
    }

    /* ------------------------------------------------------------------
     | Badges
     * ------------------------------------------------------------------ */

    /**
     * Count badges, computed once per request. Cheap queries only:
     *   reviews            pending reviews waiting for the user (My Work >
     *                      Waiting for my review; an exists() check first,
     *                      the full count only when there is one)
     *   returned           tasks assigned to the user that were returned for revision
     *   my_work            returned + reviews (the My Work entry)
     *   overdue_documents  documents the user can see that are overdue (Document::OVERDUE_DAYS)
     *
     * @return array{reviews: int, returned: int, my_work: int, overdue_documents: int}
     */
    public function badges(): array
    {
        // Kept on the request rather than on $this so that any other
        // Navigation built for the same request reuses the counts instead
        // of querying again.
        $badges = $this->request->attributes->get(self::BADGES_ATTRIBUTE);

        if (is_array($badges)) {
            return $badges;
        }

        $badges = ['reviews' => 0, 'returned' => 0, 'my_work' => 0, 'overdue_documents' => 0];

        if ($this->user) {
            $progress = app(WorkflowProgressService::class);
            $userId = (int) $this->user->id;

            if ($this->showsActionCenter()
                && TaskReview::where('reviewer_id', $userId)
                    ->whereIn('status', WorkflowProgressService::PENDING_REVIEW_STATUSES)
                    ->exists()) {
                $badges['reviews'] = $progress->pendingReviewCountFor($userId);
            }

            if ($this->showsMyTasks()) {
                $badges['returned'] = $progress->returned($progress->tasksAssignedTo($userId))->count();
            }

            if ($this->showsDocuments()) {
                $badges['overdue_documents'] = Document::query()->visibleTo($this->user)->overdue()->count();
            }

            $badges['my_work'] = $badges['returned'] + $badges['reviews'];
        }

        $this->request->attributes->set(self::BADGES_ATTRIBUTE, $badges);

        return $badges;
    }

    /** Badge text for a count, capped at "99+" so the pill keeps its size. */
    public static function badgeText(int $count): string
    {
        return $count > 99 ? '99+' : (string) $count;
    }

    /* ------------------------------------------------------------------
     | Definition
     * ------------------------------------------------------------------ */

    /**
     * The raw sidebar: every section, group and item with its visibility,
     * active and badge rules still as closures (see the class docblock for
     * the item keys). sections() evaluates it for the current user.
     *
     * @return array<int, array<string, mixed>>
     */
    public function definition(): array
    {
        $hasMyWorkRoute = Route::has('my-work.index');

        return [
            [
                'key' => 'home',
                'heading' => 'Home',
                'items' => [
                    [
                        'key' => 'dashboard',
                        'label' => 'Overview',
                        'title' => 'Dashboard',
                        'route' => 'dashboard',
                        'icon' => 'dashboard',
                        'active' => ['dashboard'],
                        'tour' => 'nav-dashboard',
                        'visible' => fn (): bool => ! $this->isStaffHome(),
                    ],
                    [
                        // One entry for the user's own work: to-dos, tasks
                        // assigned to them and reviews waiting for them are
                        // tabs of My Work. For staff /dashboard is their My
                        // Work page, so the entry is current there too.
                        'key' => 'my-work',
                        'label' => 'My Work',
                        'title' => 'Your to-dos, tasks assigned to you (My Tasks) and reviews (Action Center)',
                        'route' => $hasMyWorkRoute ? 'my-work.index' : 'dashboard',
                        'icon' => 'my-work',
                        'active' => fn (): bool => $this->request->routeIs('my-work.*')
                            || ($this->isStaffHome() && $this->request->routeIs('dashboard')),
                        'badge' => [
                            'key' => 'my_work',
                            // Red when something came back to the user, amber for reviews only.
                            'tone' => fn (): string => $this->badges()['returned'] > 0 ? 'danger' : 'warning',
                            'label' => fn (int $count): string => $this->myWorkBadgeLabel(),
                        ],
                        'tour' => 'nav-my-work',
                        'visible' => fn (): bool => $hasMyWorkRoute || $this->isStaffHome(),
                    ],
                    [
                        'key' => 'notifications',
                        'label' => 'Notifications',
                        'route' => 'notifications.index',
                        'icon' => 'notifications',
                        'active' => ['notifications.*'],
                        'tour' => 'nav-notifications',
                        'visible' => fn (): bool => Route::has('notifications.index'),
                    ],
                ],
            ],
            [
                'key' => 'work',
                'heading' => 'Plans & work',
                'items' => [
                    [
                        'key' => 'paps',
                        'label' => 'Programs, Activities, and Projects (PAPs)',
                        'title' => 'PAPs: programs, activities and projects',
                        'route' => 'paps.index',
                        'icon' => 'paps',
                        'active' => ['paps.*'],
                        'tour' => 'nav-paps',
                        'visible' => fn (): bool => $this->canOpen('paps.index', 'paps.view'),
                    ],
                    [
                        'key' => 'activities',
                        'label' => 'Activities',
                        'route' => 'activities.index',
                        'icon' => 'activities',
                        'active' => ['activities.*'],
                        'tour' => 'nav-activities',
                        'visible' => fn (): bool => $this->canOpen('activities.index', 'activities.view'),
                    ],
                    [
                        // The registry of every task the user may see. It
                        // does not light up on the My Work tabs.
                        'key' => 'tasks',
                        'label' => 'All tasks',
                        'title' => 'Tasks',
                        'route' => 'tasks.index',
                        'icon' => 'tasks',
                        'active' => ['tasks.index', 'tasks.create', 'tasks.show', 'tasks.edit'],
                        'tour' => 'nav-tasks',
                        'visible' => fn (): bool => $this->canOpen('tasks.index', 'tasks.view'),
                    ],
                    [
                        // Calendar shows activities, tasks and office entries; hide it
                        // from accounts with none of them to look at or manage.
                        'key' => 'calendar',
                        'label' => 'Calendar',
                        'route' => 'calendar.index',
                        'icon' => 'calendar',
                        'active' => ['calendar.*'],
                        'tour' => 'nav-calendar',
                        'visible' => fn (): bool => Route::has('calendar.index')
                            && ($this->allows('activities.view') || $this->allows('tasks.view') || $this->showsMyTasks() || $this->allows('calendar.manage')),
                    ],
                ],
            ],
            [
                'key' => 'records',
                'heading' => 'Records',
                'items' => [
                    [
                        // One link: the Documents page has its own
                        // Incoming / Outgoing / Digital tabs.
                        'key' => 'documents',
                        'label' => 'Documents',
                        'title' => 'Incoming, outgoing and digital documents',
                        'route' => 'documents.index',
                        'icon' => 'documents',
                        'active' => ['documents.*'],
                        'badge' => [
                            'key' => 'overdue_documents',
                            'tone' => 'danger',
                            'label' => fn (int $count): string => 'overdue',
                        ],
                        'tour' => 'nav-documents',
                        'visible' => fn (): bool => $this->showsDocuments(),
                    ],
                ],
            ],
            [
                // A single entry: no heading above it (it would repeat the label).
                'key' => 'reports',
                'heading' => null,
                'items' => [
                    [
                        'key' => 'reports',
                        'label' => 'Reports',
                        'route' => 'reports.index',
                        'icon' => 'reports',
                        'active' => ['reports.*'],
                        'tour' => 'nav-reports',
                        'visible' => fn (): bool => $this->canOpen('reports.index', 'reports.view'),
                    ],
                ],
            ],
            [
                'key' => 'settings',
                'heading' => 'Settings',
                'items' => [],
                'groups' => [
                    [
                        'key' => 'setup',
                        'heading' => 'Setup',
                        'items' => [
                            $this->adminItem('fiscal-years', 'Fiscal years', 'fiscal-years.index', 'fiscal-years', 'fiscal-year-management.view', ['fiscal-years.*'], manage: ['fiscal-year-management.create', 'fiscal-year-management.update']),
                            $this->adminItem('organization', 'Offices & divisions', 'organization.index', 'organization', 'organization-management.view', ['organization.*'], 'Organization', ['organization-management.create', 'organization-management.update']),
                            $this->adminItem('programs', 'Programs', 'programs.index', 'programs', 'programs.view', ['programs.*'], manage: ['programs.create', 'programs.update', 'outputs.create', 'outputs.update']),
                            $this->adminItem('fund-sources', 'Fund sources', 'fund-sources.index', 'fund-sources', 'fund-sources.view', ['fund-sources.*'], manage: ['fund-sources.create', 'fund-sources.update']),
                            $this->adminItem('task-types', 'Task types', 'task-types.index', 'task-types', 'task-types.view', ['task-types.*'], manage: ['task-types.create', 'task-types.update']),
                            $this->adminItem('workflow-templates', 'Review workflows', 'workflow-templates.index', 'workflow-templates', 'workflow-templates.view', ['workflow-templates.*'], 'Workflow templates', ['workflow-templates.create', 'workflow-templates.update', 'workflow-templates.delete', 'workflow-templates.activate']),
                            // Office calendar entries (holidays, meetings…): calendar.manage.
                            $this->adminItem('calendar-entries', 'Office calendar', 'calendar-entries.index', 'calendar', 'calendar.manage', ['calendar-entries.*'], 'Holidays, meetings and other office calendar entries'),
                        ],
                    ],
                    [
                        'key' => 'access',
                        'heading' => 'Access',
                        'items' => [
                            $this->adminItem('users', 'Users', 'users.index', 'users', 'user-management.view', ['users.*'], manage: ['user-management.create', 'user-management.update', 'user-management.status']),
                            $this->adminItem('roles', 'Roles & permissions', 'roles.index', 'roles', 'role-management.view', ['roles.*'], 'Roles', ['role-management.create', 'role-management.update', 'role-management.delete']),
                            // "Act as" visits (App\Services\Impersonation).
                            $this->adminItem('act-as-history', 'Act-as history', 'impersonate.index', 'history', Impersonation::PERMISSION, ['impersonate.index'], 'Who acted as another user, and when'),
                            $this->adminItem('google-drive', 'Google Drive', 'google.drive.folders.index', 'google-drive', 'google-drive.manage', ['google.drive.*']),
                        ],
                    ],
                    [
                        // Listed only once the System mode screen exists
                        // (canOpen() is false for a missing route).
                        'key' => 'system',
                        'heading' => 'System',
                        'items' => [
                            $this->adminItem('system-mode', 'System mode', 'system.index', 'settings', 'system.manage', ['system.*']),
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Visible sections, resolved for rendering. Each section has key,
     * heading (null = no heading), id (heading element id), items and
     * groups (sub-sections with the same shape, e.g. Settings > Setup).
     * Each item gains url, title, tour, active, current (aria-current value
     * or null) and badge (null or ['count', 'text', 'tone', 'label']).
     * Empty groups and sections are left out.
     *
     * @return array<int, array<string, mixed>>
     */
    public function sections(): array
    {
        if ($this->resolvedSections !== null) {
            return $this->resolvedSections;
        }

        $sections = [];

        foreach ($this->definition() as $section) {
            $items = $this->resolveItems($section['items'] ?? []);
            $groups = [];

            foreach ($section['groups'] ?? [] as $group) {
                $groupItems = $this->resolveItems($group['items']);

                if ($groupItems !== []) {
                    $groups[] = [
                        'key' => $group['key'],
                        'heading' => $group['heading'],
                        'id' => 'navHeading'.Str::studly($section['key']).Str::studly($group['key']),
                        'items' => $groupItems,
                    ];
                }
            }

            if ($items !== [] || $groups !== []) {
                $heading = $section['heading'] ?? null;

                $sections[] = [
                    'key' => $section['key'],
                    'heading' => $heading,
                    'id' => $heading ? 'navHeading'.Str::studly($section['key']) : null,
                    'items' => $items,
                    'groups' => $groups,
                ];
            }
        }

        return $this->resolvedSections = $sections;
    }

    /**
     * Visible items as a flat list keyed by item key (group items included),
     * e.g. for the quick tour to find its targets.
     *
     * @return array<string, array<string, mixed>>
     */
    public function items(): array
    {
        $flat = [];

        foreach ($this->sections() as $section) {
            foreach ($section['items'] as $item) {
                $flat[$item['key']] = $item;
            }

            foreach ($section['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    $flat[$item['key']] = $item;
                }
            }
        }

        return $flat;
    }

    /**
     * Label of the sidebar item for the current page ("Users", "Documents"),
     * shown as the module label in the topbar; null when no item is active
     * (e.g. search, profile).
     */
    public function activeLabel(): ?string
    {
        foreach ($this->items() as $item) {
            if (! empty($item['active'])) {
                return (string) $item['label'];
            }
        }

        return null;
    }

    /**
     * The My Work tab strip (my-work/partials/tabs): My list, Assigned to
     * me, Waiting for my review. A tab shows only when the user has that
     * kind of work, except the current tab, which always shows.
     *
     * @return array<int, array{key: string, label: string, title: string, url: string, current: bool, badge: array{count: int, text: string, tone: string, label: string}|null}>
     */
    public function myWorkTabs(?string $current = null): array
    {
        if (! Route::has('my-work.index')) {
            return [];
        }

        $badges = $this->badges();

        $tabs = [
            [
                'key' => 'list',
                'label' => 'My list',
                'title' => 'Your own to-dos, board and notes',
                'route' => 'my-work.index',
                'show' => true,
                'badge' => null,
            ],
            [
                'key' => 'tasks',
                'label' => 'Assigned to me',
                'title' => 'Tasks assigned to you (formerly My Tasks)',
                'route' => 'my-work.tasks',
                'show' => $this->showsMyTasks(),
                'badge' => $this->tabBadge($badges['returned'], 'danger', 'returned for revision'),
            ],
            [
                'key' => 'reviews',
                'label' => 'Waiting for my review',
                'title' => 'Tasks waiting for your review (formerly the Action Center)',
                'route' => 'my-work.reviews',
                'show' => $this->showsActionCenter(),
                'badge' => $this->tabBadge($badges['reviews'], 'warning', $badges['reviews'] === 1 ? 'pending review' : 'pending reviews'),
            ],
        ];

        $resolved = [];

        foreach ($tabs as $tab) {
            if (! Route::has($tab['route']) || ! ($tab['show'] || $tab['key'] === $current)) {
                continue;
            }

            $resolved[] = [
                'key' => $tab['key'],
                'label' => $tab['label'],
                'title' => $tab['title'],
                'url' => route($tab['route']),
                'current' => $tab['key'] === $current,
                'badge' => $tab['badge'],
            ];
        }

        return $resolved;
    }

    /* ------------------------------------------------------------------
     | Internals
     * ------------------------------------------------------------------ */

    /**
     * A Settings entry. Settings is for the people who run the system:
     * the entry shows when the user can open the page and, for pages whose
     * $ability is a read-only "view" right, also holds one of the $manage
     * rights (add / edit / …). Sector and Division Heads hold read-only
     * reference rights (fiscal years, offices, users…) for look-ups
     * elsewhere; those pages stay open to them by address but are not
     * listed under Settings. Administrators pass every check (Gate::before);
     * a custom role that manages a page (e.g. adds users) still sees it.
     *
     * @param  array<int, string>  $active
     * @param  array<int, string>  $manage  any one of these is enough; [] = no extra check
     * @return array<string, mixed>
     */
    private function adminItem(string $key, string $label, string $route, string $icon, string $ability, array $active, ?string $title = null, array $manage = []): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'title' => $title,
            'route' => $route,
            'icon' => $icon,
            'active' => $active,
            'tour' => 'nav-'.$key,
            'visible' => fn (): bool => $this->canOpen($route, $ability)
                && ($manage === [] || array_filter($manage, fn (string $right): bool => $this->allows($right)) !== []),
        ];
    }

    /**
     * Evaluate a list of definition() items for this request: drop items
     * whose `visible` closure is false, then add the url, active flag,
     * aria-current value and badge (only when its count is above 0).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function resolveItems(array $items): array
    {
        $resolved = [];

        foreach ($items as $item) {
            $visible = $item['visible'] ?? null;

            if ($visible instanceof Closure && ! $visible()) {
                continue;
            }

            $active = $item['active'] ?? [];
            $isActive = $active instanceof Closure
                ? (bool) $active()
                : ($active !== [] && $this->request->routeIs(...$active));

            $current = null;
            if ($isActive) {
                $current = isset($item['current']) && $item['current'] instanceof Closure
                    ? (string) $item['current']()
                    : 'page';
            }

            $badge = null;
            if (isset($item['badge'])) {
                $count = (int) ($this->badges()[$item['badge']['key']] ?? 0);

                if ($count > 0) {
                    $tone = $item['badge']['tone'] ?? 'danger';

                    $badge = [
                        'count' => $count,
                        'text' => self::badgeText($count),
                        'tone' => $tone instanceof Closure ? (string) $tone() : $tone,
                        'label' => ($item['badge']['label'] ?? fn (int $c): string => '')($count),
                    ];
                }
            }

            $resolved[] = array_merge($item, [
                'url' => route($item['route'], $item['params'] ?? []),
                'title' => $item['title'] ?? null,
                'tour' => $item['tour'] ?? null,
                'active' => $isActive,
                'current' => $current,
                'badge' => $badge,
            ]);
        }

        return $resolved;
    }

    /**
     * Badge for a My Work tab, or null when there is nothing to show.
     *
     * @return array{count: int, text: string, tone: string, label: string}|null
     */
    private function tabBadge(int $count, string $tone, string $label): ?array
    {
        return $count > 0
            ? ['count' => $count, 'text' => self::badgeText($count), 'tone' => $tone, 'label' => $label]
            : null;
    }

    /**
     * Screen-reader text after the My Work count, e.g. "returned for revision".
     * When both kinds are present the combined count alone would be ambiguous,
     * so each part is spelled out ("to act on: 2 returned for revision, 1
     * pending review").
     */
    private function myWorkBadgeLabel(): string
    {
        $badges = $this->badges();
        $parts = [];

        if ($badges['returned'] > 0) {
            $parts[] = [$badges['returned'], 'returned for revision'];
        }

        if ($badges['reviews'] > 0) {
            $parts[] = [$badges['reviews'], $badges['reviews'] === 1 ? 'pending review' : 'pending reviews'];
        }

        if (count($parts) === 1) {
            return $parts[0][1];
        }

        return 'to act on: '.implode(', ', array_map(fn (array $part): string => $part[0].' '.$part[1], $parts));
    }
}
