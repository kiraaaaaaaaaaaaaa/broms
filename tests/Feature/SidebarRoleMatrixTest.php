<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Database\Seeders\FiscalYearManagementPermissionSeeder;
use Database\Seeders\FundSourceManagementPermissionSeeder;
use Database\Seeders\OrganizationalManagementPermissionSeeder;
use Database\Seeders\OutputManagementPermissionSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ProgramManagementPermissionSeeder;
use Database\Seeders\RoleManagementPermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SystemManagementPermissionSeeder;
use Database\Seeders\TaskTypePermissionSeeder;
use Database\Seeders\UserManagementPermissionSeeder;
use Database\Seeders\WorkflowTemplatePermissionSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Sidebar by role (plan Step 16): for each standard role, with the
 * permission matrix DatabaseSeeder seeds, the exact sidebar entries, that
 * every visible link (sidebar, My Work tabs, user menu) opens without a
 * 403/500, that Settings is for administrators only, and that My Work tabs
 * and badges appear only when the user has that kind of work.
 *
 * The phone menu is the same <aside> (it slides in), so it follows the same
 * rules; the test checks there is no second navigation list.
 *
 * Fixtures: ReportTestCase (+ the full permission matrix).
 */
class SidebarRoleMatrixTest extends ReportTestCase
{
    // Sidebar labels per section, in display order.
    private const HOME = ['Overview', 'My Work', 'Notifications'];

    private const WORK = ['Programs & projects (PAPs)', 'Activities', 'All tasks', 'Calendar', 'Documents'];

    private const SETTINGS = [
        'Fiscal years', 'Offices & divisions', 'Programs', 'Fund sources', 'Task types', 'Review workflows', 'Office calendar',
        'Users', 'Roles & permissions', 'Act-as history', 'Google Drive',
        'System mode',
    ];

    private User $superAdmin;

    private User $reviewer;

    private User $noRole;

    /**
     * Adds the full permission matrix and three extra users: a Super
     * Administrator, a Reviewer (ROD) and a user with no role.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // The full permission matrix, as DatabaseSeeder seeds it (Sector
        // and Division Heads then hold read-only reference permissions).
        $this->seed([
            UserManagementPermissionSeeder::class,
            RoleManagementPermissionSeeder::class,
            OrganizationalManagementPermissionSeeder::class,
            TaskTypePermissionSeeder::class,
            FiscalYearManagementPermissionSeeder::class,
            WorkflowTemplatePermissionSeeder::class,
            FundSourceManagementPermissionSeeder::class,
            ProgramManagementPermissionSeeder::class,
            OutputManagementPermissionSeeder::class,
            SystemManagementPermissionSeeder::class,
            PermissionSeeder::class,
            RoleSeeder::class,
        ]);

        $this->superAdmin = $this->makeUser('Super Administrator', $this->ids['odg'], null, null, 'Sara Super');
        $this->reviewer = $this->makeUser('Reviewer', $this->ids['ros'], $this->ids['rod'], null, 'Rashid Reviewer');
        $this->noRole = User::factory()->create(['name' => 'Nadia Norole', 'office_id' => $this->ids['ros']]);
    }

    /**
     * Role name => [test property holding that user, expected sidebar labels in order].
     *
     * @return array<string, array{0: string, 1: array<int, string>}>
     */
    private function matrix(): array
    {
        $everything = [...self::HOME, ...self::WORK, 'Reports', ...self::SETTINGS];
        $manager = [...self::HOME, ...self::WORK, 'Reports'];

        return [
            'Super Administrator' => ['superAdmin', $everything],
            'System Administrator' => ['admin', $everything],
            'Sector Head' => ['sectorHead', $manager],
            'Division Head' => ['divisionHead', $manager],
            'Supervisor' => ['supervisor', $manager],
            // Reviewers have their own dashboard (Overview); no Reports.
            'Reviewer' => ['reviewer', [...self::HOME, ...self::WORK]],
            // Staff: My Work is their home page, so no separate Overview.
            'Staff' => ['staff', ['My Work', 'Notifications', ...self::WORK]],
            'No role' => ['noRole', ['My Work', 'Notifications']],
        ];
    }

    /**
     * Requests $url as $user, asserts HTTP 200 and returns the HTML.
     */
    private function html(User $user, string $url): string
    {
        $response = $this->actingAs($user->fresh())->get($url);

        $this->assertSame(200, $response->getStatusCode(), "{$user->name} could not open {$url} (HTTP {$response->getStatusCode()}).");

        return $response->getContent();
    }

    /**
     * Cuts the <aside class="sidebar"> element out of a full page.
     */
    private function sidebar(string $html): string
    {
        $start = strpos($html, '<aside class="sidebar"');
        $this->assertNotFalse($start, 'No sidebar on the page.');

        return substr($html, $start, strpos($html, '</aside>', $start) - $start);
    }

    /**
     * Sidebar nav links with decoded labels and URLs.
     *
     * @return array<int, array{label: string, url: string}> Sidebar links in order.
     */
    private function links(string $sidebar): array
    {
        preg_match_all('/<a href="([^"]+)" class="nav-link[^"]*"[^>]*>.*?<span class="nav-text">([^<]+)<\/span>/s', $sidebar, $matches, PREG_SET_ORDER);

        return array_map(fn (array $m): array => [
            'label' => html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5),
            'url' => html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5),
        ], $matches);
    }

    /**
     * Links in the My Work tab strip; empty when the page has no tab strip.
     *
     * @return array<int, array{label: string, url: string}> My Work tab links.
     */
    private function myWorkTabs(string $html): array
    {
        if (! preg_match('/<nav class="mw-hub-tabs".*?<\/nav>/s', $html, $nav)) {
            return [];
        }

        preg_match_all('/<a href="([^"]+)"[^>]*class="mw-hub-tab[^"]*".*?<span>([^<]+)<\/span>/s', $nav[0], $matches, PREG_SET_ORDER);

        return array_map(fn (array $m): array => [
            'label' => html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5),
            'url' => html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5),
        ], $matches);
    }

    /**
     * Creates a For Review staff task on PAP-T-001 with a review row for
     * $reviewer in $status, and logs the forward to review order 1 so the
     * review counts as waiting on that reviewer.
     */
    private function addReview(User $reviewer, string $status = 'Pending'): void
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'For Review', now()->addDays(3));

        DB::table('task_reviews')->insert([
            'task_id' => $task->id,
            'reviewer_id' => $reviewer->id,
            'review_order' => 1,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('task_activity_logs')->insert([
            'task_id' => $task->id,
            'user_id' => $this->staff->id,
            'action' => 'Workflow Group Forwarded',
            'details' => json_encode(['review_order' => 1]),
            'created_at' => now(),
        ]);
    }

    /* ------------------------------------------------------------------
     | Sidebar entries per role
     * ------------------------------------------------------------------ */

    /**
     * Sidebar labels match matrix() exactly, in order, and every link returns 200.
     */
    public function test_each_role_sees_exactly_its_sidebar_entries_and_every_link_opens(): void
    {
        foreach ($this->matrix() as $role => [$property, $expected]) {
            $user = $this->{$property};
            $links = $this->links($this->sidebar($this->html($user, route('notifications.index'))));

            $this->assertSame($expected, array_column($links, 'label'), "Sidebar for {$role}");

            foreach ($links as $link) {
                $response = $this->actingAs($user->fresh())->get($link['url']);

                $this->assertSame(200, $response->getStatusCode(), "{$role}: \"{$link['label']}\" ({$link['url']}) returned HTTP {$response->getStatusCode()}.");
            }
        }
    }

    public function test_settings_are_for_administrators_only(): void
    {
        foreach ($this->matrix() as $role => [$property]) {
            $sidebar = $this->sidebar($this->html($this->{$property}, route('notifications.index')));
            $isAdmin = in_array($role, ['Super Administrator', 'System Administrator'], true);

            foreach (['>Settings<', '>Setup<', '>Access<', '>System<'] as $heading) {
                $isAdmin
                    ? $this->assertStringContainsString($heading, $sidebar, "{$role}: {$heading}")
                    : $this->assertStringNotContainsString($heading, $sidebar, "{$role}: {$heading}");
            }
        }

        // Heads hold read-only reference permissions: the pages still open
        // (nothing changed in access), they are just not in the sidebar.
        foreach (['fiscal-years.index', 'organization.index', 'users.index'] as $route) {
            $this->actingAs($this->sectorHead->fresh())->get(route($route))->assertOk();
        }

        // Admin-only pages stay closed to everyone else.
        foreach (['roles.index', 'task-types.index', 'google.drive.folders.index', 'system.index'] as $route) {
            foreach (['sectorHead', 'divisionHead', 'supervisor', 'reviewer', 'staff', 'noRole'] as $property) {
                $this->actingAs($this->{$property}->fresh())->get(route($route))->assertForbidden();
            }
        }
    }

    public function test_a_role_that_manages_a_settings_page_sees_that_page_only(): void
    {
        // A custom role allowed to add and edit users (e.g. HR) keeps its
        // way to the Users page; nothing else in Settings appears.
        $role = Role::create(['name' => 'HR Officer', 'description' => 'Manages user accounts.']);
        $role->permissions()->sync(DB::table('permissions')->whereIn('name', ['user-management.view', 'user-management.create'])->pluck('id'));

        $hr = User::factory()->create(['name' => 'Hana HR', 'office_id' => $this->ids['odg']]);
        $hr->roles()->attach($role->id);

        $links = $this->links($this->sidebar($this->html($hr, route('notifications.index'))));

        $this->assertSame(['My Work', 'Notifications', 'Users'], array_column($links, 'label'));
        $this->html($hr, route('users.index'));
    }

    /* ------------------------------------------------------------------
     | Topbar user menu and phone menu
     * ------------------------------------------------------------------ */

    /**
     * Every role gets the same four user-menu links (profile, tour, guide, install), all opening.
     */
    public function test_user_menu_links_open_for_every_role_and_admin_shortcuts_stay_hidden(): void
    {
        foreach ($this->matrix() as $role => [$property]) {
            $user = $this->{$property};
            $html = $this->html($user, route('notifications.index'));

            // One navigation for desktop and phone: the sidebar slides in
            // on small screens (#sidebarToggle), there is no second menu.
            $this->assertSame(1, substr_count($html, '<aside class="sidebar"'), $role);
            $this->assertSame(substr_count($html, 'class="nav-link'), substr_count($this->sidebar($html), 'class="nav-link'), $role);
            $this->assertStringContainsString('aria-controls="appSidebar"', $html, $role);

            preg_match('/<div class="user-menu__panel".*?<\/ul>/s', $html, $menu);
            $this->assertNotEmpty($menu, $role);

            preg_match_all('/<a href="([^"]+)" class="user-menu__item"/', $menu[0], $hrefs);
            $this->assertCount(4, $hrefs[1], "{$role}: profile, tour, guide, install");

            foreach (array_unique($hrefs[1]) as $href) {
                $url = strtok(html_entity_decode($href, ENT_QUOTES | ENT_HTML5), '#');
                $this->html($user, $url);
            }

            // No Settings shortcuts in the user menu for anyone.
            $this->assertStringNotContainsString(route('system.index'), $menu[0], $role);
            $this->assertStringNotContainsString(route('users.index'), $menu[0], $role);
        }
    }

    /**
     * In Demo mode everyone sees the demo strip; only administrators get its link to System mode.
     */
    public function test_demo_strip_links_to_system_mode_only_for_administrators(): void
    {
        SystemSetting::set(SystemSetting::MODE, SystemSetting::MODE_DEMO);
        SystemSetting::set(SystemSetting::SETUP_COMPLETED_AT, now()->toIso8601String());

        foreach ($this->matrix() as $role => [$property]) {
            $html = $this->html($this->{$property}, route('notifications.index'));
            $isAdmin = in_array($role, ['Super Administrator', 'System Administrator'], true);

            $this->assertStringContainsString('DEMO MODE', $html, $role);
            $isAdmin
                ? $this->assertStringContainsString('class="demo-strip__link"', $html, $role)
                : $this->assertStringNotContainsString('class="demo-strip__link"', $html, $role);
        }
    }

    /* ------------------------------------------------------------------
     | My Work tabs and badges
     * ------------------------------------------------------------------ */

    public function test_my_work_tabs_follow_the_users_work_and_every_tab_opens(): void
    {
        $expected = [
            // Roles that review always see where their reviews land.
            'Super Administrator' => ['My list', 'Assigned to me', 'Waiting for my review'],
            'System Administrator' => ['My list', 'Assigned to me', 'Waiting for my review'],
            'Sector Head' => ['My list', 'Assigned to me', 'Waiting for my review'],
            'Division Head' => ['My list', 'Assigned to me', 'Waiting for my review'],
            'Supervisor' => ['My list', 'Assigned to me', 'Waiting for my review'],
            'Reviewer' => ['My list', 'Assigned to me', 'Waiting for my review'],
            // Staff cannot review: no empty review tab.
            'Staff' => ['My list', 'Assigned to me'],
            // Nothing assigned, nothing to review: no tab strip at all.
            'No role' => [],
        ];

        foreach ($this->matrix() as $role => [$property]) {
            $user = $this->{$property};
            $tabs = $this->myWorkTabs($this->html($user, route('my-work.index')));

            $this->assertSame($expected[$role], array_column($tabs, 'label'), "My Work tabs for {$role}");

            foreach ($tabs as $tab) {
                $this->html($user, $tab['url']);
            }
        }
    }

    /**
     * A user with no role gains My Work tabs, the Calendar entry and a review badge once given work.
     */
    public function test_users_without_a_task_role_get_tabs_once_they_have_work(): void
    {
        // An assignment gives "Assigned to me"; being named as a reviewer
        // gives "Waiting for my review", with its count.
        $this->makeTask($this->papRod, $this->noRole, 'In Progress', now()->addDays(4));
        $this->addReview($this->noRole);

        $html = $this->html($this->noRole, route('my-work.index'));
        $tabs = $this->myWorkTabs($html);

        $this->assertSame(['My list', 'Assigned to me', 'Waiting for my review'], array_column($tabs, 'label'));

        foreach ($tabs as $tab) {
            $this->html($this->noRole, $tab['url']);
        }

        // Calendar shows their assigned tasks, so it is listed now too.
        $links = $this->links($this->sidebar($html));
        $this->assertSame(['My Work', 'Notifications', 'Calendar'], array_column($links, 'label'));
        foreach ($links as $link) {
            $this->html($this->noRole, $link['url']);
        }

        $this->assertMatchesRegularExpression('/<span class="nav-text">My Work<\/span>\s*<span class="count-badge count-badge--warning nav-badge">1<span class="visually-hidden"> pending review<\/span>/', $html);
    }

    public function test_badges_appear_only_when_there_is_something_to_act_on(): void
    {
        // Nothing pending anywhere: no badge in the sidebar or the tabs.
        foreach ($this->matrix() as $role => [$property]) {
            $html = $this->html($this->{$property}, route('my-work.index'));

            $this->assertStringNotContainsString('nav-badge', $this->sidebar($html), $role);
            $this->assertDoesNotMatchRegularExpression('/class="mw-hub-tab[^"]*".*?count-badge/s', $html, $role);
        }

        // A pending review for the Supervisor: badge on My Work and on the tab.
        $this->addReview($this->supervisor);

        $html = $this->html($this->supervisor, route('my-work.index'));
        $this->assertMatchesRegularExpression('/<span class="nav-text">My Work<\/span>\s*<span class="count-badge count-badge--warning nav-badge">1</', $this->sidebar($html));
        $this->assertMatchesRegularExpression('/<span>Waiting for my review<\/span>\s*<span class="count-badge count-badge--warning">1</', $html);

        // A completed review does not count.
        $this->addReview($this->reviewer, 'Approved');
        $this->assertStringNotContainsString('nav-badge', $this->sidebar($this->html($this->reviewer, route('my-work.index'))));
    }
}
