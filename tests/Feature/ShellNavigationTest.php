<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * App shell: layouts/app (assets, topbar search, user menu, notifications,
 * flash) and components/sidebar (icons, role entries, count badges,
 * Documents active state).
 *
 * Fixtures: ReportTestCase.
 */
class ShellNavigationTest extends ReportTestCase
{
    /**
     * Renders $url (default: the notifications page) as $user and returns the HTML.
     */
    private function page($user, ?string $url = null): string
    {
        return $this->actingAs($user)
            ->get($url ?? route('notifications.index'))
            ->assertOk()
            ->getContent();
    }

    /**
     * Cuts the <aside class="sidebar"> element out of a full page.
     */
    private function sidebar(string $html): string
    {
        $start = strpos($html, '<aside class="sidebar"');
        $end = strpos($html, '</aside>', $start);

        return substr($html, $start, $end - $start);
    }

    /**
     * Inserts a Received Incoming document held and owned by ROD, uploaded by
     * staff; $attributes overrides any column. Returns the document id.
     */
    private function insertDocument(array $attributes): int
    {
        return DB::table('documents')->insertGetId(array_merge([
            'title' => 'Letter',
            'subject' => 'Letter',
            'classification' => 'Incoming',
            'tracking_status' => 'Received',
            'status_changed_at' => now(),
            'holder_type' => 'division',
            'holder_office_id' => $this->ids['ros'],
            'holder_division_id' => $this->ids['rod'],
            'owner_office_id' => $this->ids['ros'],
            'owner_division_id' => $this->ids['rod'],
            'uploaded_by' => $this->staff->id,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    /* ------------------------------------------------------------------
     | Layout
     * ------------------------------------------------------------------ */

    /**
     * Fonts and stylesheets come from public/ with ?v= cache busters, in cascade order.
     */
    public function test_layout_loads_self_hosted_fonts_and_icons_only(): void
    {
        $html = $this->page($this->staff);

        $this->assertStringNotContainsString('cdnjs.cloudflare.com', $html);
        $this->assertStringNotContainsString('font-awesome', $html);
        $this->assertDoesNotMatchRegularExpression('/<link[^>]+href="https?:\/\/(?!localhost)/i', $html);

        foreach ([
            'vendor/public-sans/public-sans.css',
            'vendor/fontawesome/css/fontawesome.min.css',
            'vendor/fontawesome/css/solid.min.css',
            'css/base.css',
            'css/legacy.css',
            'css/components.css',
            'css/shell.css',
        ] as $asset) {
            $this->assertStringContainsString(asset($asset).'?v=', $html, $asset);
            $this->assertFileExists(public_path($asset));
        }

        // Fonts first, then the core files in cascade order, then the shell.
        $this->assertLessThan(strpos($html, asset('css/base.css')), strpos($html, asset('vendor/public-sans/public-sans.css')));
        $this->assertLessThan(strpos($html, asset('css/legacy.css')), strpos($html, asset('css/base.css')));
        $this->assertLessThan(strpos($html, asset('css/components.css')), strpos($html, asset('css/legacy.css')));
        $this->assertLessThan(strpos($html, asset('css/shell.css')), strpos($html, asset('css/components.css')));
        $this->assertStringNotContainsString('css/app.css', $html);
        $this->assertStringContainsString('Skip to main content', $html);
    }

    public function test_topbar_has_labelled_global_search_and_user_menu(): void
    {
        $html = $this->page($this->staff);

        $this->assertStringContainsString('action="'.route('search.index').'"', $html);
        $this->assertStringContainsString('<label for="globalSearch" class="visually-hidden">Search BROMS</label>', $html);
        $this->assertStringContainsString('name="q"', $html);
        $this->assertStringContainsString('placeholder="Search control no., PAP, title…"', $html);
        $this->assertStringContainsString('aria-keyshortcuts="/"', $html);

        $this->assertStringContainsString('id="userMenuToggle"', $html);
        $this->assertStringContainsString('aria-controls="userMenu"', $html);
        $this->assertStringContainsString('aria-label="Account menu for Jamal Usman"', $html);
        $this->assertStringContainsString('href="'.route('profile.show').'"', $html);
        $this->assertStringContainsString('My profile', $html);
        $this->assertStringContainsString('action="'.route('logout').'"', $html);
        $this->assertStringContainsString('Sign out', $html);

        // No inline handlers left in the shell.
        $this->assertStringNotContainsString('onclick="closeSidebar()"', $html);
        $this->assertStringNotContainsString('onclick="toggleSidebar()"', $html);
        $this->assertStringNotContainsString('onclick="toggleNotifications()"', $html);

        // Mobile sidebar: in-panel close button.
        $this->assertStringContainsString('id="sidebarClose" aria-label="Close navigation"', $html);
    }

    public function test_main_landmark_wraps_page_content_not_the_topbar(): void
    {
        $html = $this->page($this->staff);

        $this->assertSame(1, substr_count($html, '<main'));
        $this->assertMatchesRegularExpression('/<main class="content-area" id="mainContent" tabindex="-1">/', $html);
        $this->assertStringContainsString('<div class="main-area" id="mainArea">', $html);
        // The topbar (search, user menu) comes before <main>, not inside it.
        $this->assertLessThan(strpos($html, '<main'), strpos($html, '<header class="topbar">'));
        $this->assertLessThan(strpos($html, '<main'), strpos($html, 'id="userMenuToggle"'));
    }

    /**
     * Keyboard focus lands on a link when a menu opens, never on a submit button.
     */
    public function test_menus_open_on_a_safe_initial_item(): void
    {
        $html = $this->page($this->staff, route('my-work.index'));

        // No notifications: "View all notifications" is the initial target.
        $this->assertMatchesRegularExpression('/class="notification-view-all"\s+data-menu-initial/', $html);
        $this->assertMatchesRegularExpression('/class="user-menu__item" data-menu-initial/', $html);
        $this->assertStringContainsString("menu.panel.querySelector('[data-menu-initial]')", $html);
        // Never the "Mark all as read" submit button.
        $this->assertDoesNotMatchRegularExpression('/notification-mark-all"[^>]*data-menu-initial/', $html);
    }

    public function test_search_value_is_kept_in_the_topbar_on_the_results_page(): void
    {
        $html = $this->page($this->staff, route('search.index', ['q' => 'caravan']));

        $this->assertMatchesRegularExpression('/id="globalSearch"\s+name="q"\s+value="caravan"/', $html);
    }

    /**
     * A legacy notification with an absolute URL is linked through notifications.open in the topbar dropdown.
     */
    public function test_notification_items_open_through_the_open_route(): void
    {
        $id = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'App\\Notifications\\TaskAssignedNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->staff->id,
            'data' => json_encode(['task_title' => 'Prepare tax map', 'message' => 'You were assigned a task.', 'url' => 'http://localhost:8000/tasks/1']),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $html = $this->page($this->staff, route('my-work.index'));

        $start = strpos($html, 'id="notificationDropdown"');
        $dropdown = substr($html, $start, strpos($html, 'id="userMenuToggle"') - $start);

        $this->assertStringContainsString('href="'.route('notifications.open', $id).'"', $dropdown);
        $this->assertStringNotContainsString('localhost:8000/tasks/1', $dropdown);
        $this->assertStringContainsString('aria-label="Notifications, 1 unread"', $html);

        // The first notification, not "Mark all as read", receives focus on open.
        $this->assertMatchesRegularExpression('/class="notification-item unread"\s+data-menu-initial/', $dropdown);
        $this->assertDoesNotMatchRegularExpression('/class="notification-view-all"\s+data-menu-initial/', $dropdown);
    }

    /**
     * Pages can hide the flash (suppress_flash) or just the error summary (flash_summary = off).
     */
    public function test_layout_renders_flash_once_and_pages_can_suppress_it(): void
    {
        $dir = storage_path('framework/testing/shell-views');
        // Throwaway views extending layouts.app: default, flash suppressed, and error summary off.
        File::ensureDirectoryExists($dir);
        File::put($dir.'/plain.blade.php', "@extends('layouts.app')\n@section('content')<p>Body</p>@endsection\n");
        File::put($dir.'/suppressed.blade.php', "@extends('layouts.app')\n@section('suppress_flash', true)\n@section('content')<p>Body</p>@endsection\n");
        File::put($dir.'/nosummary.blade.php', "@extends('layouts.app')\n@section('flash_summary', 'off')\n@section('content')<p>Body</p>@endsection\n");

        $this->app['view']->addNamespace('shelltest', $dir);

        // Test-only routes rendering those views, plus one that redirects to them
        // with a success flash and a validation error.
        Route::middleware(['web', 'auth'])->group(function () {
            Route::get('/_shell/plain', fn () => view('shelltest::plain'));
            Route::get('/_shell/suppressed', fn () => view('shelltest::suppressed'));
            Route::get('/_shell/nosummary', fn () => view('shelltest::nosummary'));
            // Session data is JSON-serialized, so errors must come from a real redirect.
            Route::post('/_shell/fail/{to}', fn (string $to) => redirect('/_shell/'.$to)
                ->with('success', 'Saved the record.')
                ->withErrors(['name' => 'The name field is required.']));
        });

        try {
            $plain = $this->actingAs($this->staff)
                ->followingRedirects()
                ->post('/_shell/fail/plain')
                ->assertOk()
                ->getContent();

            $this->assertSame(1, substr_count($plain, 'class="x-flash-stack"'));
            $this->assertSame(1, substr_count($plain, 'Saved the record.'));
            $this->assertStringContainsString('The name field is required.', $plain);
            // The flash sits inside the main content, before the page body.
            $this->assertLessThan(strpos($plain, '<p>Body</p>'), strpos($plain, 'class="x-flash-stack"'));
            $this->assertGreaterThan(strpos($plain, 'id="mainContent"'), strpos($plain, 'class="x-flash-stack"'));

            $suppressed = $this->actingAs($this->staff)
                ->withSession(['success' => 'Saved the record.'])
                ->get('/_shell/suppressed')
                ->getContent();

            $this->assertStringNotContainsString('class="x-flash-stack"', $suppressed);

            $noSummary = $this->actingAs($this->staff)
                ->followingRedirects()
                ->post('/_shell/fail/nosummary')
                ->getContent();

            $this->assertStringContainsString('Saved the record.', $noSummary);
            $this->assertStringNotContainsString('The name field is required.', $noSummary);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /* ------------------------------------------------------------------
     | Sidebar
     * ------------------------------------------------------------------ */

    public function test_sidebar_uses_font_awesome_icons_not_inline_svg(): void
    {
        $sidebar = $this->sidebar($this->page($this->admin));

        $this->assertStringNotContainsString('<svg', $sidebar);
        $this->assertStringContainsString('fa-solid fa-gauge-high fa-fw', $sidebar);
        $this->assertStringContainsString('fa-solid fa-users fa-fw', $sidebar);
        $this->assertStringNotContainsString('›', $sidebar);
    }

    /**
     * Staff get My Work instead of Overview, also when visiting /dashboard.
     */
    public function test_staff_sidebar_has_one_my_work_entry_and_no_dashboard(): void
    {
        $sidebar = $this->sidebar($this->page($this->staff, route('dashboard')));

        $this->assertStringNotContainsString('<span class="nav-text">Overview</span>', $sidebar);
        $this->assertSame(1, substr_count($sidebar, '<span class="nav-text">My Work</span>'));
        // On /dashboard (which is their My Work page) the entry is current.
        $this->assertMatchesRegularExpression('/href="'.preg_quote(route('my-work.index'), '/').'"\s+class="nav-link active"\s+aria-current="page"/', $sidebar);
        // My Tasks and the Action Center are My Work tabs now.
        $this->assertStringNotContainsString('<span class="nav-text">My Tasks</span>', $sidebar);
        $this->assertStringNotContainsString('<span class="nav-text">Action Center</span>', $sidebar);
        $this->assertStringContainsString('<span class="nav-text">Calendar</span>', $sidebar);
    }

    /**
     * The Overview entry (formerly Dashboard) and My Work both appear for a Supervisor.
     */
    public function test_supervisor_sidebar_keeps_dashboard_and_my_work(): void
    {
        $sidebar = $this->sidebar($this->page($this->supervisor));

        $this->assertSame(1, substr_count($sidebar, '<span class="nav-text">Overview</span>'));
        // The old name stays as a tooltip.
        $this->assertMatchesRegularExpression('/title="Dashboard"\s+data-tour="nav-dashboard"/', $sidebar);
        $this->assertSame(1, substr_count($sidebar, '<span class="nav-text">My Work</span>'));
    }

    public function test_user_without_roles_sees_no_task_or_calendar_entries(): void
    {
        $nobody = User::factory()->create(['name' => 'No Role Yet']);

        $sidebar = $this->sidebar($this->page($nobody));

        $this->assertStringNotContainsString('<span class="nav-text">All tasks</span>', $sidebar);
        $this->assertStringNotContainsString('<span class="nav-text">Calendar</span>', $sidebar);
        $this->assertStringNotContainsString('>Settings<', $sidebar);
    }

    /**
     * Badges count tasks returned for revision and overdue documents (staff) and reviews waiting on the viewer (Sector Head).
     */
    public function test_sidebar_count_badges(): void
    {
        $forRevision = DB::table('task_statuses')->where('name', 'For Revision')->value('id');
        $forReview = DB::table('task_statuses')->where('name', 'For Review')->value('id');

        // Returned to the staff member.
        $this->overdueTask->update(['status_id' => $forRevision]);

        // Overdue document the staff member can see (held by their division).
        $this->insertDocument([
            'document_code' => 'I-2026-11-0009',
            'tracking_status' => 'Routed',
            'status_changed_at' => now()->subDays(Document::OVERDUE_DAYS + 2),
        ]);

        $staffSidebar = $this->sidebar($this->page($this->staff));

        $this->assertStringContainsString('<span class="count-badge count-badge--danger nav-badge">1<span class="visually-hidden"> returned for revision</span></span>', $staffSidebar);
        $this->assertStringContainsString('<span class="count-badge count-badge--danger nav-badge">1<span class="visually-hidden"> overdue</span></span>', $staffSidebar);

        // A review forwarded to the Sector Head.
        $task = $this->makeTask($this->papRod, $this->staff, 'For Review', now()->addDays(3));
        DB::table('task_reviews')->insert([
            'task_id' => $task->id,
            'reviewer_id' => $this->sectorHead->id,
            'review_order' => 1,
            'status' => 'Pending',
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
        $task->update(['status_id' => $forReview]);

        $headSidebar = $this->sidebar($this->page($this->sectorHead));

        $this->assertStringContainsString('<span class="count-badge count-badge--warning nav-badge">1<span class="visually-hidden"> pending review</span></span>', $headSidebar);

        // The legal staff member sees none of these.
        $legalSidebar = $this->sidebar($this->page($this->legalStaff));
        $this->assertStringNotContainsString('nav-badge', $legalSidebar);
    }

    /**
     * The single Documents link is marked current on a document page and on a filtered list.
     */
    public function test_documents_is_one_direct_link_active_on_every_document_page(): void
    {
        $id = $this->insertDocument(['document_code' => 'O-2026-11-0005', 'classification' => 'Outgoing']);
        $documents = route('documents.index');

        foreach ([route('documents.show', $id), route('documents.index', ['classification' => 'Outgoing'])] as $url) {
            $sidebar = $this->sidebar($this->page($this->staff, $url));

            $this->assertMatchesRegularExpression('/href="'.preg_quote($documents, '/').'"\s+class="nav-link active"\s+aria-current="page"/', $sidebar);
            $this->assertStringNotContainsString('classification=', $sidebar);
            $this->assertStringNotContainsString('nav-submenu', $sidebar);
        }
    }

    /**
     * Section order and labels for an administrator; Settings is hidden from staff and supervisors.
     */
    public function test_sidebar_sections_use_plain_labels_with_old_names_as_tooltips(): void
    {
        $sidebar = $this->sidebar($this->page($this->admin));

        $this->assertInOrder(['>Home<', '>Plans &amp; work<', '>Records<', '>Settings<', '>Setup<', '>Access<'], $sidebar);

        foreach ([
            'Programs &amp; projects (PAPs)' => route('paps.index'),
            'All tasks' => route('tasks.index'),
            'Offices &amp; divisions' => route('organization.index'),
            'Review workflows' => route('workflow-templates.index'),
            'Roles &amp; permissions' => route('roles.index'),
        ] as $label => $url) {
            $this->assertMatchesRegularExpression('/href="'.preg_quote($url, '/').'"[^>]*>\s*<span class="nav-icon">.*?<\/span>\s*<span class="nav-text">'.preg_quote($label, '/').'<\/span>/s', $sidebar, $label);
        }

        $this->assertStringContainsString('title="Workflow templates"', $sidebar);
        $this->assertStringContainsString('title="Organization"', $sidebar);
        $this->assertStringContainsString('title="Roles"', $sidebar);
        $this->assertStringContainsString('role="group" aria-labelledby="navHeadingSettingsSetup"', $sidebar);

        // Settings > System > System mode, after Setup and Access.
        $this->assertInOrder(['>Setup<', '>Access<', '>System<', '>System mode<'], $sidebar);
        $this->assertStringContainsString('role="group" aria-labelledby="navHeadingSettingsSystem"', $sidebar);
        $this->assertStringContainsString('href="'.route('system.index').'"', $sidebar);

        // Settings only for those who can open its pages.
        $this->assertStringNotContainsString('>Settings<', $this->sidebar($this->page($this->staff)));
        $this->assertStringNotContainsString('>Settings<', $this->sidebar($this->page($this->supervisor)));
    }

    /**
     * Asserts each needle occurs in $haystack after the previous one.
     */
    private function assertInOrder(array $needles, string $haystack): void
    {
        $offset = 0;

        foreach ($needles as $needle) {
            $position = strpos($haystack, $needle, $offset);
            $this->assertNotFalse($position, $needle);
            $offset = $position + strlen($needle);
        }
    }
}
