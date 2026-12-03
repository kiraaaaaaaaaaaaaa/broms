<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\DashboardMetrics;
use Illuminate\Support\Facades\DB;

/**
 * Every figure and name on the role dashboards links to the filtered list
 * the link contract names (docs/DESIGN-SYSTEM.md), and only when the viewer
 * can open it; otherwise it is plain text.
 *
 * Fixtures: ReportTestCase. PAP-T-001 (ROD) has one overdue In Progress
 * task and one completed task, both assigned to Jamal Usman (Staff,
 * Assessment Section).
 */
class DashboardLinksTest extends ReportTestCase
{
    /**
     * The escaped href="..." attribute of a task-list link with these
     * filters, built the same way the dashboards build it.
     */
    private function tasksUrl(array $filters): string
    {
        return 'href="' . e(DashboardMetrics::taskListUrl($filters)) . '"';
    }

    /**
     * Removes one permission from a seeded role. Callers re-load the user
     * with fresh() so the change is picked up.
     */
    private function revoke(string $role, string $permission): void
    {
        Role::where('name', $role)->firstOrFail()
            ->permissions()
            ->detach(Permission::where('name', $permission)->value('id'));
    }

    /**
     * Inserts a document of the given logbook, held by ROD and last moved
     * 30 days ago, so it counts as overdue on the admin dashboard.
     */
    private function insertOverdueDocument(string $classification, string $code): void
    {
        DB::table('documents')->insert([
            'document_code' => $code,
            'title' => 'Letter ' . $code,
            'subject' => 'Letter ' . $code,
            'classification' => $classification,
            'tracking_status' => 'Routed',
            'status_changed_at' => now()->subDays(30),
            'holder_type' => 'division',
            'holder_office_id' => $this->ids['ros'],
            'holder_division_id' => $this->ids['rod'],
            'uploaded_by' => $this->admin->id,
            'created_at' => now()->subDays(31),
            'updated_at' => now()->subDays(30),
        ]);
    }

    public function test_task_list_url_drops_empty_filters(): void
    {
        $this->assertSame(route('tasks.index'), DashboardMetrics::taskListUrl([]));
        $this->assertSame(
            route('tasks.index', ['division' => 4, 'open' => 1]),
            DashboardMetrics::taskListUrl(['division' => 4, 'status' => null, 'open' => true, 'overdue' => false, 'search' => ''])
        );
    }

    public function test_office_figures_link_to_filtered_task_lists(): void
    {
        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($this->tasksUrl(['open' => 1]), false)
            ->assertSee($this->tasksUrl(['overdue' => 1]), false)
            // Zero counts are not links.
            ->assertDontSee($this->tasksUrl(['status' => DashboardMetrics::STATUS_IN_REVIEW]), false)
            // Legend items carry the status.
            ->assertSee($this->tasksUrl(['status' => 'In Progress']), false)
            ->assertSee('dashboards-ui.css', false);
    }

    public function test_admin_console_links_users_and_overdue_documents_by_logbook(): void
    {
        // Overdue Incoming and Outgoing documents (none Digital), an inactive user and a user with no role.
        $this->insertOverdueDocument('Incoming', 'I-2026-11-0101');
        $this->insertOverdueDocument('Outgoing', 'O-2026-11-0102');
        $this->staff->update(['is_active' => false]);
        User::factory()->create(['name' => 'No Role Yet']);

        $response = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();

        $response
            ->assertSee('href="' . e(route('users.index', ['status' => 'active'])) . '"', false)
            ->assertSee('href="' . e(route('users.index', ['status' => 'inactive'])) . '"', false)
            ->assertSee('href="' . e(route('users.index', ['role_id' => 'none'])) . '"', false)
            ->assertSee('href="' . e(route('documents.index', ['classification' => 'Incoming', 'status' => 'overdue'])) . '"', false)
            ->assertSee('href="' . e(route('documents.index', ['classification' => 'Outgoing', 'status' => 'overdue'])) . '"', false)
            ->assertDontSee('href="' . e(route('documents.index', ['classification' => 'Digital', 'status' => 'overdue'])) . '"', false)
            ->assertSee('href="' . route('workflow-templates.index') . '"', false)
            ->assertSee('reminders and queued uploads are going through')
            ->assertDontSee('artisan');
    }

    public function test_sector_head_division_and_workload_links(): void
    {
        $rod = $this->ids['rod'];
        $staffId = $this->staff->id;

        $this->actingAs($this->sectorHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('<a href="' . e(route('reports.index', ['division_id' => $rod])) . '">Revenue Operations Division</a>', false)
            ->assertSee($this->tasksUrl(['division' => $rod, 'open' => 1]), false)
            ->assertSee($this->tasksUrl(['division' => $rod, 'overdue' => 1]), false)
            ->assertSee('<a href="' . e(DashboardMetrics::taskListUrl(['assignee' => $staffId])) . '">Jamal Usman</a>', false)
            ->assertSee($this->tasksUrl(['assignee' => $staffId, 'open' => 1]), false)
            ->assertSee($this->tasksUrl(['assignee' => $staffId, 'overdue' => 1]), false)
            ->assertSee($this->tasksUrl(['assignee' => $staffId, 'status' => 'Completed']), false)
            ->assertSee('overdue tasks for Jamal Usman')
            // Jamal has nothing in review: plain zero, no link.
            ->assertDontSee($this->tasksUrl(['assignee' => $staffId, 'status' => DashboardMetrics::STATUS_IN_REVIEW]), false)
            ->assertSee('class="x-control-no__value">PAP-T-001</a>', false);
    }

    public function test_division_names_are_plain_text_without_reports_permission(): void
    {
        $this->revoke('Sector Head', 'reports.view');

        $this->actingAs($this->sectorHead->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Revenue Operations Division')
            ->assertDontSee('href="' . e(route('reports.index', ['division_id' => $this->ids['rod']])) . '"', false);
    }

    public function test_division_head_figures_are_scoped_to_the_division(): void
    {
        $rod = $this->ids['rod'];

        $this->actingAs($this->divisionHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($this->tasksUrl(['division' => $rod, 'open' => 1]), false)
            ->assertSee($this->tasksUrl(['division' => $rod, 'overdue' => 1]), false)
            ->assertSee($this->tasksUrl(['division' => $rod, 'assignee' => $this->staff->id, 'overdue' => 1]), false)
            ->assertSee('href="' . route('paps.show', $this->papRod->id) . '" class="x-control-no__value">PAP-T-001</a>', false)
            ->assertSee('href="' . route('activities.show', $this->overdueTask->pap_activity_id) . '"', false);
    }

    public function test_pap_codes_and_activities_are_plain_text_without_permission(): void
    {
        $this->revoke('Division Head', 'paps.view');
        $this->revoke('Division Head', 'activities.view');

        $this->actingAs($this->divisionHead->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('<span class="x-control-no__value">PAP-T-001</span>', false)
            ->assertDontSee('href="' . route('paps.show', $this->papRod->id) . '"', false)
            ->assertSee('Tax Caravan Cotabato')
            ->assertDontSee('href="' . route('activities.show', $this->overdueTask->pap_activity_id) . '"', false)
            ->assertDontSee('more activities in Activities');
    }

    public function test_supervisor_strip_links_to_task_lists(): void
    {
        // Turn the completed fixture task into a returned (For Revision) one.
        DB::table('tasks')->where('id', $this->completedTask->id)->update([
            'status_id' => DB::table('task_statuses')->where('name', 'For Revision')->value('id'),
        ]);

        $response = $this->actingAs($this->supervisor)->get(route('dashboard'))->assertOk();

        $section = $this->supervisor->organizational_unit_id;

        // Strip links carry the section, so the list matches the figures
        // (a Supervisor's list also holds tasks they created or review in
        // other sections). Person links stay assignee-only.
        $response
            ->assertSee($this->tasksUrl(['section' => $section, 'open' => 1]), false)
            ->assertSee($this->tasksUrl(['section' => $section, 'status' => DashboardMetrics::STATUS_RETURNED]), false)
            ->assertDontSee($this->tasksUrl(['open' => 1]), false)
            ->assertSee('<span>0 in review</span>', false)
            ->assertDontSee('href="#section-tasks"', false)
            ->assertDontSee('href="#team"', false)
            ->assertSee('<a href="' . e(DashboardMetrics::taskListUrl(['assignee' => $this->staff->id])) . '">Jamal Usman</a>', false)
            ->assertSee($this->tasksUrl(['assignee' => $this->staff->id, 'status' => DashboardMetrics::STATUS_RETURNED]), false);

        // The context strip points at the returned list, not an anchor.
        $this->assertSame(
            DashboardMetrics::taskListUrl(['section' => $section, 'status' => DashboardMetrics::STATUS_RETURNED]),
            $response->viewData('context')['action']['href']
        );
    }

    public function test_supervisor_without_a_section_gets_division_scoped_links(): void
    {
        $this->supervisor->update(['organizational_unit_id' => null]);

        $this->actingAs($this->supervisor->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($this->tasksUrl(['division' => $this->ids['rod'], 'open' => 1]), false);
    }

    public function test_more_overdue_link_uses_the_overdue_filter(): void
    {
        $papRod = $this->papRod;

        // Enough extra overdue tasks to overflow the admin's overdue list.
        for ($i = 0; $i < 9; $i++) {
            $this->makeTask($papRod, $this->staff, 'In Progress', now()->subDays(3 + $i));
        }

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('<a href="' . e(DashboardMetrics::taskListUrl(['overdue' => 1])) . '" class="dash-more-link">', false)
            ->assertSee('more overdue in the task list');
    }

    public function test_division_panels_are_capped_with_more_links(): void
    {
        $limit = \App\Http\Controllers\DashboardController::DIVISION_LIST_LIMIT;

        // One overdue task from the fixtures, plus $limit + 2 more.
        for ($i = 0; $i < $limit + 2; $i++) {
            $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->subDays(3 + $i));
            $this->makeTask($this->papRod, $this->staff, 'For Revision', now()->addDays(3 + $i));
            $this->makeTask($this->papRod, $this->staff, 'For Review', now()->addDays(3 + $i));
        }

        $response = $this->actingAs($this->divisionHead)->get(route('dashboard'))->assertOk();

        $this->assertCount($limit, $response->viewData('overdueTasks'));
        $this->assertCount($limit, $response->viewData('returnedTasks'));
        $this->assertCount($limit, $response->viewData('inReviewTasks'));

        $summary = $response->viewData('summary');
        $division = $this->ids['rod'];
        $more = fn (array $filters) => '<a href="' . e(DashboardMetrics::taskListUrl(['division' => $division] + $filters)) . '" class="dash-more-link">';

        $response
            ->assertSee($more(['overdue' => 1]), false)
            ->assertSee(($summary['overdue'] - $limit) . ' more overdue in the task list')
            ->assertSee($more(['status' => DashboardMetrics::STATUS_RETURNED]), false)
            ->assertSee(($summary['returned'] - $limit) . ' more returned in the task list')
            ->assertSee($more(['status' => DashboardMetrics::STATUS_IN_REVIEW]), false)
            ->assertSee(($summary['in_review'] - $limit) . ' more in review in the task list')
            // Panel counts are the totals, not the list length.
            ->assertSee('<span class="dash-panel-count">' . $summary['overdue'] . ' tasks</span>', false);
    }

    public function test_dashboard_headings_do_not_skip_levels(): void
    {
        foreach ([$this->admin, $this->sectorHead, $this->divisionHead, $this->supervisor] as $user) {
            $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<h2 class="panel__title"/', $html, $user->name);
            $this->assertStringNotContainsString('<h4', $html, $user->name);
        }

        // The Reviewer dashboard too.
        $reviewer = $this->makeUser('Reviewer', $this->ids['odg'], $this->ids['ld'], null, 'Rina Reviewer');

        $this->actingAs($reviewer)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('<h2 class="panel__title"', false);
    }

    public function test_upcoming_activities_label_only_ongoing_items(): void
    {
        // Fixture "Tax Caravan Cotabato" runs from 20 days ago to 5 days ahead.
        \App\Models\PapActivity::create([
            'pap_id' => $this->papRod->id,
            'title' => 'Future Tax Forum',
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(11)->toDateString(),
            'status' => 'Planned',
        ]);

        $html = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('Future Tax Forum', $html);
        $this->assertSame(1, substr_count($html, '<span class="dash-upcoming-when">Ongoing</span>'));
        $this->assertStringNotContainsString('<span class="dash-upcoming-when">Upcoming</span>', $html);

        $css = file_get_contents(public_path('css/dashboards-ui.css'));
        $this->assertDoesNotMatchRegularExpression('/\.dash-upcoming-when\s*\{\s*display:\s*none/', $css);
    }

    public function test_reviewer_history_pap_code_links_only_when_visible(): void
    {
        // An LD reviewer with one completed review of the ROD task.
        $reviewer = $this->makeUser('Reviewer', $this->ids['odg'], $this->ids['ld'], null, 'Rina Reviewer');

        DB::table('task_reviews')->insert([
            'task_id' => $this->completedTask->id,
            'reviewer_id' => $reviewer->id,
            'review_order' => 1,
            'status' => 'Completed',
            'reviewed_at' => now()->subDay(),
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDay(),
        ]);

        // Reviewing a task opens its PAP (PapScope "own").
        $this->actingAs($reviewer)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('href="' . route('paps.show', $this->papRod->id) . '" class="x-control-no__value">PAP-T-001</a>', false)
            ->assertSee(now()->subDay()->display());
    }

    public function test_dashboard_pages_use_the_shared_icon_and_panel_markup(): void
    {
        foreach ([$this->admin, $this->sectorHead, $this->divisionHead, $this->supervisor] as $user) {
            $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

            $this->assertStringContainsString('class="panel__title"', $html, $user->name);
            $this->assertStringContainsString('class="table', $html, $user->name);
            $this->assertStringNotContainsString('dash-table', $html, $user->name);
            $this->assertStringNotContainsString('href="#"', $html, $user->name);
            $this->assertDoesNotMatchRegularExpression('/<i class="fa-(regular|brands)/', $html, $user->name);
        }

        $css = file_get_contents(public_path('css/dashboards-ui.css'));
        $this->assertStringNotContainsString('gradient', $css);
        $this->assertStringNotContainsString('uppercase', $css);
    }
}
