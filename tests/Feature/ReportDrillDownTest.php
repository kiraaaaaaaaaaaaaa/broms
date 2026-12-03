<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Task;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;

/**
 * Report drill-downs: rows link to the record or to the filtered list (link
 * contract), only where the viewer may follow the link, and never in the
 * print view.
 *
 * Fixtures: ReportTestCase (Jamal Usman's overdue task on PAP-T-001).
 */
class ReportDrillDownTest extends ReportTestCase
{
    /**
     * Renders reports.generate for $type with $query as $user (default: the
     * ROD Division Head) and returns the HTML.
     */
    private function report(string $type, array $query = [], $user = null): string
    {
        return $this->actingAs($user ?? $this->divisionHead)
            ->get(route('reports.generate', ['type' => $type] + $query))
            ->assertOk()
            ->getContent();
    }

    public function test_task_completion_rows_link_to_the_task_list_by_assignee_or_division(): void
    {
        $html = $this->report('task-completion');

        $this->assertStringContainsString('<a href="' . e(route('tasks.index', ['assignee' => $this->staff->id])) . '">Jamal Usman</a>', $html);
        // Jamal has one overdue task: the figure links to ?assignee=&overdue=1.
        $this->assertStringContainsString('href="' . e(route('tasks.index', ['assignee' => $this->staff->id, 'overdue' => 1])) . '"', $html);
        $this->assertStringContainsString('href="' . e(route('tasks.index', ['assignee' => $this->staff->id, 'open' => 1])) . '"', $html);

        $byDivision = $this->report('task-completion', ['group_by' => 'division']);
        $this->assertStringContainsString('<a href="' . e(route('tasks.index', ['division' => $this->ids['rod']])) . '">Revenue Operations Division</a>', $byDivision);

        // Sections have no task-list filter: plain text.
        $bySection = $this->report('task-completion', ['group_by' => 'section']);
        $this->assertStringContainsString('Assessment Section', $bySection);
        $this->assertStringNotContainsString('>Assessment Section</a>', $bySection);

        $print = $this->report('task-completion', ['print' => 1]);
        $this->assertStringNotContainsString(e(route('tasks.index', ['assignee' => $this->staff->id])), $print);
    }

    /**
     * The service rows expose the group type and id that the drill-down links use.
     */
    public function test_task_completion_rows_carry_group_ids(): void
    {
        $filters = app(ReportService::class)->filters(request(), $this->divisionHead, 'task-completion');
        $rows = app(ReportService::class)->taskCompletion($this->divisionHead, $filters)['rows'];

        $row = $rows->firstWhere('name', 'Jamal Usman');
        $this->assertSame('person', $row['group_type']);
        $this->assertSame($this->staff->id, $row['group_id']);
    }

    public function test_activity_monitoring_links_pap_and_next_task_with_permission_checks(): void
    {
        $html = $this->report('activity-monitoring');

        $this->assertStringContainsString('href="' . route('paps.show', $this->papRod) . '" class="mono">PAP-T-001</a>', $html);
        $taskUrl = route('tasks.show', ['task' => $this->overdueTask, 'from' => 'report:activity-monitoring']);
        $this->assertStringContainsString('<a href="' . e($taskUrl) . '">' . e($this->overdueTask->title) . '</a>', $html);

        $rows = app(ReportService::class)->activityMonitoring($this->divisionHead, app(ReportService::class)->filters(request(), $this->divisionHead, 'activity-monitoring'))['rows'];
        $this->assertSame($this->overdueTask->id, $rows->first()['next_task_id']);
        $this->assertTrue($rows->first()['next_task_can_open']);

        // A reports-only role: no PAP or activity links (paps.view / activities.view missing).
        $role = Role::create(['name' => 'Report Reader', 'description' => 'reports.view only']);
        $role->permissions()->attach(DB::table('permissions')->where('name', 'reports.view')->value('id'));
        $reader = $this->makeUser('Report Reader', $this->ids['ros'], $this->ids['rod'], null, 'Rita Reader');

        $readerHtml = $this->report('activity-monitoring', [], $reader);
        $this->assertStringNotContainsString('href="' . route('paps.show', $this->papRod) . '"', $readerHtml);
        $this->assertStringNotContainsString('href="' . route('activities.show', 1) . '"', $readerHtml);

        $papReport = $this->report('pap-accomplishment', [], $reader);
        $this->assertStringNotContainsString('href="' . route('paps.show', $this->papRod) . '"', $papReport);
    }

    public function test_overdue_report_links_title_and_pap(): void
    {
        $html = $this->report('overdue-tasks');

        $taskUrl = route('tasks.show', ['task' => $this->overdueTask, 'from' => 'report:overdue-tasks']);
        $this->assertStringContainsString('<a href="' . e($taskUrl) . '">' . e($this->overdueTask->title) . '</a>', $html);
        $this->assertStringContainsString('href="' . route('paps.show', $this->papRod) . '" class="mono">PAP-T-001</a>', $html);
        $this->assertStringContainsString($this->overdueTask->due_date->display(), $html);

        $print = $this->report('overdue-tasks', ['print' => 1]);
        $this->assertStringNotContainsString('href="' . e($taskUrl) . '"', $print);
        $this->assertStringNotContainsString('href="' . route('paps.show', $this->papRod) . '"', $print);
    }

    public function test_hub_honours_division_id_and_carries_it_to_every_report(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('reports.index', ['division_id' => $this->ids['rod']]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<option value="' . $this->ids['rod'] . '"\s+selected>Revenue Operations Division<\/option>/', $html);
        $this->assertStringContainsString('division_id=' . $this->ids['rod'], $html);
        $this->assertStringContainsString('reports/pap-accomplishment?', $html);

        // Out of scope: dropped, never carried.
        $html = $this->actingAs($this->divisionHead)
            ->get(route('reports.index', ['division_id' => $this->ids['ld']]))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString('division_id=' . $this->ids['ld'], $html);
    }

    public function test_report_page_uses_the_page_header_and_apply_reset(): void
    {
        $html = $this->report('pap-accomplishment');

        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('>Reports</a>', $html);
        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn--primary">.*?Apply<\/button>/s', $html);
        $this->assertStringNotContainsString('rpt-crumbs', $html);
    }

    public function test_division_rows_count_the_same_tasks_the_division_task_list_shows(): void
    {
        // A Revenue Operations staff member working on a Legal Division PAP:
        // the task counts in the Legal Division row, as /tasks?division= does.
        $this->makeTask($this->papLd, $this->staff, 'In Progress', now()->addDays(5));

        $filters = app(ReportService::class)->filters(request()->merge(['group_by' => 'division']), $this->admin, 'task-completion');
        $report = app(ReportService::class)->taskCompletion($this->admin, $filters);
        $this->assertSame('division', $report['group_by']);
        $this->assertNotEmpty($report['rows']);

        foreach ($report['rows'] as $row) {
            $this->assertNotNull($row['group_id']);
            $expected = Task::whereHas('pap', fn ($q) => $q->where('division_id', $row['group_id']))
                ->whereHas('status', fn ($q) => $q->where('name', '!=', 'Cancelled'))
                ->count();
            $this->assertSame($expected, $row['assigned'], $row['name']);
        }

        $this->assertNotNull($report['rows']->firstWhere('group_id', $this->ids['ld']));

        $html = $this->report('task-completion', ['group_by' => 'division'], $this->admin);
        $this->assertStringContainsString('Grouped by the division that owns the task', $html);
        $this->assertStringContainsString('<a href="' . e(route('tasks.index', ['division' => $this->ids['ld']])) . '">Legal Division</a>', $html);
    }

    /**
     * Filter options read "All divisions" rather than "... in scope", and the result heading is "Results".
     */
    public function test_report_pages_do_not_repeat_titles_and_filters_use_short_options(): void
    {
        $hub = $this->actingAs($this->admin)->get(route('reports.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Choose a report', $hub);
        $this->assertStringNotContainsString('in scope</option>', $hub);
        $this->assertStringContainsString('<option value="">All divisions</option>', $hub);

        $html = $this->report('task-completion', [], $this->admin);
        $this->assertStringContainsString('id="report-result-title">Results</h3>', $html);
        $this->assertStringContainsString('For Supervisors and Division Heads reviewing', $html);
        $this->assertStringNotContainsString('in scope</option>', $html);
    }
}
