<?php

namespace Tests\Feature;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\Role;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\PapScope;
use App\Support\Navigation;
use App\Support\Roles;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Foundations shared by every page: the one role rule (App\Support\Roles,
 * User helpers), the declarative sidebar (App\Support\Navigation via
 * ShellComposer), the default pager view and the base Controller's
 * rows-per-page helpers.
 *
 * Fixtures: ReportTestCase.
 */
class ShellFoundationTest extends ReportTestCase
{
    /**
     * Creates a user holding the named roles (none for an empty array).
     */
    private function userWithRoles(array $roles): User
    {
        $user = User::factory()->create();

        foreach ($roles as $role) {
            $user->roles()->attach(Role::where('name', $role)->value('id'));
        }

        return $user->fresh();
    }

    /**
     * An anonymous Controller subclass exposing the protected perPage() and
     * paginateCollection() helpers for direct testing.
     */
    private function pagingController(): Controller
    {
        return new class extends Controller
        {
            /**
             * Proxy for Controller::perPage().
             */
            public function rows(Request $request, string $key = 'per_page'): int
            {
                return $this->perPage($request, $key);
            }

            /**
             * Proxy for Controller::paginateCollection().
             */
            public function page(array $items, int $perPage, Request $request): LengthAwarePaginator
            {
                return $this->paginateCollection($items, $perPage, $request);
            }
        };
    }

    /* ------------------------------------------------------------------
     | One role rule
     * ------------------------------------------------------------------ */

    /**
     * Every admin-role list in the app reuses Roles::ADMIN.
     */
    public function test_admin_role_lists_all_point_at_one_constant(): void
    {
        $this->assertSame(['Super Administrator', 'System Administrator'], Roles::ADMIN);
        $this->assertSame(Roles::ADMIN, AppServiceProvider::ADMIN_ROLES);
        $this->assertSame(Roles::ADMIN, Document::ADMIN_ROLES);
        $this->assertSame(Roles::ADMIN, PapScope::ADMIN_ROLES);
    }

    /**
     * Checks isAdmin(), primaryRole(), dashboardVariant(), homeRoute() and isStaffHome() per role.
     */
    public function test_user_role_helpers_follow_the_dashboard_rule(): void
    {
        $this->assertTrue($this->admin->isAdmin());
        $this->assertSame('System Administrator', $this->admin->primaryRole());
        $this->assertSame(Roles::DASHBOARD_OFFICE, $this->admin->dashboardVariant());
        $this->assertSame('dashboard', $this->admin->homeRoute());

        $this->assertSame(Roles::DASHBOARD_SECTOR, $this->sectorHead->dashboardVariant());
        $this->assertSame(Roles::DASHBOARD_DIVISION, $this->divisionHead->dashboardVariant());
        $this->assertSame(Roles::DASHBOARD_SUPERVISOR, $this->supervisor->dashboardVariant());
        $this->assertFalse($this->supervisor->isStaffHome());

        $this->assertFalse($this->staff->isAdmin());
        $this->assertSame('Staff', $this->staff->primaryRole());
        $this->assertTrue($this->staff->isStaffHome());
        $this->assertSame('my-work.index', $this->staff->homeRoute());

        // A pure reviewer has their own dashboard; Reviewer + Staff is staff.
        $this->assertSame(Roles::DASHBOARD_REVIEWER, $this->userWithRoles(['Reviewer'])->dashboardVariant());
        $both = $this->userWithRoles(['Reviewer', 'Staff']);
        $this->assertSame(Roles::DASHBOARD_STAFF, $both->dashboardVariant());
        $this->assertSame('Staff', $both->primaryRole());

        // Most senior role wins.
        $this->assertSame('Sector Head', $this->userWithRoles(['Supervisor', 'Sector Head'])->primaryRole());

        $nobody = $this->userWithRoles([]);
        $this->assertNull($nobody->primaryRole());
        $this->assertTrue($nobody->isStaffHome());
    }

    /* ------------------------------------------------------------------
     | Declarative navigation
     * ------------------------------------------------------------------ */

    /**
     * Compares the sidebar items Navigation builds for staff and for an administrator.
     */
    public function test_navigation_items_follow_role_and_permission_rules(): void
    {
        $staffItems = (new Navigation($this->staff, Request::create('/')))->items();

        $this->assertArrayHasKey('my-work', $staffItems);
        $this->assertArrayNotHasKey('dashboard', $staffItems);
        // My Tasks and the Action Center are My Work tabs, not sidebar entries.
        $this->assertArrayNotHasKey('my-tasks', $staffItems);
        $this->assertArrayNotHasKey('action-center', $staffItems);
        $this->assertArrayNotHasKey('users', $staffItems);
        $this->assertArrayNotHasKey('google-drive', $staffItems);

        $staffTabs = (new Navigation($this->staff, Request::create('/')))->myWorkTabs('list');
        $this->assertSame(['list', 'tasks'], array_column($staffTabs, 'key'));

        $adminItems = (new Navigation($this->admin, Request::create('/')))->items();

        foreach (['dashboard', 'my-work', 'users', 'roles', 'fiscal-years', 'organization', 'documents'] as $key) {
            $this->assertArrayHasKey($key, $adminItems, $key);
        }

        // Documents is one link; its page has the Incoming/Outgoing/Digital tabs.
        $this->assertArrayNotHasKey('documents-incoming', $adminItems);
        $this->assertSame(route('documents.index'), $adminItems['documents']['url']);

        // Settings > System > System mode (system.manage): administrators only.
        $this->assertSame(route('system.index'), $adminItems['system-mode']['url']);
        $this->assertArrayNotHasKey('system-mode', $staffItems);

        // Every entry names its quick-tour target.
        foreach ($adminItems as $key => $item) {
            $this->assertNotEmpty($item['tour'], $key);
        }
    }

    /**
     * Sections and groups with nothing visible are dropped instead of rendered empty.
     */
    public function test_user_without_roles_gets_no_empty_sidebar_sections(): void
    {
        $sections = (new Navigation($this->userWithRoles([]), Request::create('/')))->sections();

        foreach ($sections as $section) {
            $this->assertTrue($section['items'] !== [] || $section['groups'] !== [], $section['key']);

            foreach ($section['groups'] as $group) {
                $this->assertNotEmpty($group['items'], $group['key']);
            }
        }

        $this->assertNotContains('settings', array_column($sections, 'key'));
    }

    public function test_sidebar_links_carry_tour_targets(): void
    {
        $html = $this->actingAs($this->staff)
            ->get(route('notifications.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-tour="nav-my-work"', $html);
        $this->assertStringContainsString('data-tour="nav-notifications"', $html);
        $this->assertStringContainsString('role="group" aria-labelledby="navHeadingHome"', $html);
        $this->assertStringContainsString('id="navHeadingHome"', $html);
        $this->assertStringContainsString('data-tour="nav-documents"', $html);
        // No Documents submenu (and no expander) any more.
        $this->assertStringNotContainsString('data-nav-expander', $html);
        $this->assertStringNotContainsString('navDocumentsMenu', $html);
    }

    /* ------------------------------------------------------------------
     | One pager, rows per page
     * ------------------------------------------------------------------ */

    /**
     * Laravel's default links() view renders the app's own pager markup.
     */
    public function test_default_paginator_view_is_the_app_pager(): void
    {
        $paginator = new LengthAwarePaginator(range(1, 10), 30, 10, 2, ['path' => url('/things')]);

        $html = (string) $paginator->links();

        $this->assertStringContainsString('<nav class="pager" aria-label="Pagination">', $html);
        $this->assertStringContainsString('rel="prev"', $html);
        $this->assertStringNotContainsString('<svg', $html);

        // Every list uses the default pager; the old alias partial is gone.
        $this->assertFileDoesNotExist(resource_path('views/organizational-management/partials/pagination.blade.php'));

        $this->assertFileExists(public_path('css/table-tools.css'));
        $this->assertStringContainsString('.pager ul', file_get_contents(public_path('css/table-tools.css')));
    }

    public function test_layout_loads_the_table_tools_stylesheet(): void
    {
        $this->actingAs($this->staff)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee(asset('css/table-tools.css').'?v=', false);
    }

    /**
     * Anything other than 5, 10 or 50 (including arrays) falls back to 10.
     */
    public function test_per_page_accepts_only_the_offered_choices(): void
    {
        $controller = $this->pagingController();

        $this->assertSame([5, 10, 50], Controller::PER_PAGE_OPTIONS);
        $this->assertSame(10, $controller->rows(Request::create('/x')));
        $this->assertSame(5, $controller->rows(Request::create('/x', 'GET', ['per_page' => '5'])));
        $this->assertSame(50, $controller->rows(Request::create('/x', 'GET', ['per_page' => '50'])));

        foreach (['7', '100000', '-5', 'abc', '5.5', ''] as $bad) {
            $this->assertSame(10, $controller->rows(Request::create('/x', 'GET', ['per_page' => $bad])), $bad);
        }
        $this->assertSame(10, $controller->rows(Request::create('/x', 'GET', ['per_page' => ['5']])));

        // Separate keys for several tables on one page.
        $this->assertSame(50, $controller->rows(Request::create('/x', 'GET', ['offices_per_page' => '50']), 'offices_per_page'));
    }

    /**
     * A page past the end is clamped to the last page; links keep the request's other query parameters.
     */
    public function test_paginate_collection_keeps_filters_and_clamps_the_page(): void
    {
        $controller = $this->pagingController();

        $request = Request::create('/reviews', 'GET', ['status' => 'Pending', 'page' => '2']);
        $this->app->instance('request', $request);

        $page = $controller->page(range(1, 12), 5, $request);

        $this->assertSame(12, $page->total());
        $this->assertSame(2, $page->currentPage());
        $this->assertSame([6, 7, 8, 9, 10], $page->items());
        $this->assertStringContainsString('status=Pending', $page->nextPageUrl());
        $this->assertStringContainsString('page=3', $page->nextPageUrl());

        $request = Request::create('/reviews', 'GET', ['page' => '99']);
        $this->app->instance('request', $request);

        $last = $controller->page(range(1, 12), 5, $request);
        $this->assertSame(3, $last->currentPage());
        $this->assertSame([11, 12], $last->items());

        // The links keep the given request's filters, not the global request's.
        $other = Request::create('/reviews', 'GET', ['division' => '4']);
        $next = $controller->page(range(1, 12), 5, $other)->nextPageUrl();
        $this->assertStringContainsString('division=4', $next);
        $this->assertStringNotContainsString('page=99', $next);
    }
}
