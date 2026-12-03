<?php

namespace Tests\Feature;

use App\Models\TaskReview;
use App\Services\ReportService;

/**
 * Reports hub and report generation (ReportService): permission and
 * division/sector scoping, the computed figures, CSV export, the print
 * view, and the shared money component on report and PAP pages.
 *
 * Fixtures: ReportTestCase.
 */
class ReportGenerationTest extends ReportTestCase
{
    /**
     * Every ReportService::TYPES title is listed on the hub for a Division Head.
     */
    public function test_hub_lists_every_report_for_a_head(): void
    {
        $response = $this->actingAs($this->divisionHead)->get(route('reports.index'));

        $response->assertOk();

        foreach (ReportService::TYPES as $meta) {
            $response->assertSee($meta['title']);
        }
    }

    public function test_every_report_renders_for_an_admin(): void
    {
        foreach (array_keys(ReportService::TYPES) as $type) {
            $this->actingAs($this->admin)
                ->get(route('reports.generate', $type))
                ->assertOk()
                ->assertSee(ReportService::TYPES[$type]['title']);
        }
    }

    public function test_staff_without_reports_permission_is_refused(): void
    {
        $this->actingAs($this->staff)->get(route('reports.index'))->assertForbidden();
        $this->actingAs($this->staff)->get(route('reports.generate', 'pap-accomplishment'))->assertForbidden();
    }

    public function test_unknown_report_type_is_not_found(): void
    {
        $this->actingAs($this->admin)->get('/reports/everything')->assertNotFound();
    }

    public function test_division_head_sees_only_own_division_paps(): void
    {
        foreach (['pap-accomplishment', 'activity-monitoring', 'budget-utilization'] as $type) {
            $this->actingAs($this->divisionHead)
                ->get(route('reports.generate', $type))
                ->assertOk()
                ->assertDontSee('PAP-T-002');
        }

        $this->actingAs($this->divisionHead)
            ->get(route('reports.generate', 'pap-accomplishment'))
            ->assertSee('PAP-T-001');

        $this->actingAs($this->otherDivisionHead)
            ->get(route('reports.generate', 'pap-accomplishment'))
            ->assertSee('PAP-T-002')
            ->assertDontSee('PAP-T-001');
    }

    public function test_division_filter_outside_scope_is_ignored(): void
    {
        // Asking for the Legal Division does not widen a ROD head's scope.
        $this->actingAs($this->divisionHead)
            ->get(route('reports.generate', ['type' => 'pap-accomplishment', 'division_id' => $this->ids['ld']]))
            ->assertOk()
            ->assertSee('PAP-T-001')
            ->assertDontSee('PAP-T-002');
    }

    /**
     * A Sector Head sees only the sector's PAPs; a Supervisor sees the unit's overdue task.
     */
    public function test_sector_head_and_supervisor_scopes(): void
    {
        $this->actingAs($this->sectorHead)
            ->get(route('reports.generate', 'budget-utilization'))
            ->assertSee('PAP-T-001')
            ->assertDontSee('PAP-T-002');

        $this->actingAs($this->supervisor)
            ->get(route('reports.generate', 'overdue-tasks'))
            ->assertOk()
            ->assertSee(ReportService::controlNo($this->overdueTask))
            ->assertDontSee('PAP-T-002');
    }

    /**
     * Checks ReportService figures against the ReportTestCase budget, tasks and activity.
     */
    public function test_report_figures(): void
    {
        $service = app(ReportService::class);
        $filters = $service->filters(request(), $this->admin, 'budget-utilization');

        $budget = $service->budgetUtilization($this->admin, $filters);
        $rod = $budget['rows']->firstWhere('pap_code', 'PAP-T-001');
        $this->assertSame(1000000.0, $rod['allotment']);
        $this->assertSame(400000.0, $rod['obligations']);
        $this->assertSame(40.0, $rod['utilization_pct']);
        $this->assertSame(25.0, $rod['disbursement_pct']);

        $overdue = $service->overdueTasks($this->admin, $service->filters(request(), $this->admin, 'overdue-tasks'));
        $row = $overdue['rows']->firstWhere('task_id', $this->overdueTask->id);
        $this->assertSame(5, $row['days_overdue']);

        // Jamal has two tasks; the completed one finished before its due date.
        $completion = $service->taskCompletion($this->admin, $service->filters(request(), $this->admin, 'task-completion'));
        $jamal = $completion['rows']->firstWhere('name', 'Jamal Usman');
        $this->assertSame(2, $jamal['assigned']);
        $this->assertSame(1, $jamal['completed']);
        $this->assertSame(100.0, $jamal['on_time_pct']);

        $accomplishment = $service->papAccomplishment($this->admin, $service->filters(request(), $this->admin, 'pap-accomplishment'));
        $pap = $accomplishment['rows']->firstWhere('pap_code', 'PAP-T-001');
        $this->assertSame(1, $pap['activities_total']);
        $this->assertSame(0, $pap['activities_completed']);
        $this->assertSame(50.0, $pap['task_pct']);

        $activities = $service->activityMonitoring($this->admin, $service->filters(request(), $this->admin, 'activity-monitoring'));
        // The activity has a past-due task, so it is Delayed.
        $this->assertSame('Delayed', $activities['rows']->first()['status']);
    }

    /**
     * The CSV starts with a UTF-8 BOM, has a header row and a dated filename.
     */
    public function test_csv_export_has_bom_header_row_and_filename(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('reports.generate', ['type' => 'budget-utilization', 'export' => 'csv']));

        $response->assertOk();
        $this->assertStringStartsWith('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString(
            'broms_budget-utilization_FY2026_'.now('Asia/Manila')->format('Y-m-d').'.csv',
            $response->headers->get('Content-Disposition')
        );

        $body = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);

        $lines = preg_split('/\r?\n/', trim(substr($body, 3)));
        $this->assertSame(
            ['PAP Code', 'PAP', 'Fund Source', 'Expense Class', 'Object Code', 'Particulars', 'Allotment (₱)', 'Obligations (₱)', 'Disbursements (₱)', 'Unobligated Balance (₱)', 'Utilization %', 'Disbursement Rate %'],
            str_getcsv($lines[0], ',', '"', '')
        );
        $this->assertStringContainsString('1000000.00,400000.00,100000.00,600000.00,40.0,25.0', $body);
    }

    public function test_every_report_exports_csv(): void
    {
        foreach (array_keys(ReportService::TYPES) as $type) {
            $response = $this->actingAs($this->admin)
                ->get(route('reports.generate', ['type' => $type, 'export' => 'csv']));

            $response->assertOk();
            $this->assertStringStartsWith('text/csv', $response->headers->get('Content-Type'));
            $this->assertNotEmpty(trim($response->streamedContent()));
        }
    }

    /**
     * The signature block names the scope and the Division Head (Faisal Abas).
     */
    public function test_print_view_has_letterhead_and_signature_block(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('reports.generate', ['type' => 'pap-accomplishment', 'print' => 1]))
            ->assertOk()
            ->assertSee('Bangsamoro Revenue Office')
            ->assertSee('Fiscal Year 2026')
            ->assertSee('Prepared by')
            ->assertSee('Reviewed by')
            ->assertSee('Approved by')
            ->assertSee('Revenue Operations Division (division)')
            ->assertSee('Faisal Abas');
    }

    /**
     * A review returned via the admin status override counts as a return in the task completion report.
     */
    public function test_task_completion_counts_returns_made_through_the_review_status_route(): void
    {
        $review = TaskReview::create([
            'task_id' => $this->overdueTask->id,
            'reviewer_id' => $this->supervisor->id,
            'review_order' => 1,
            'status' => 'Received',
        ]);

        // The status override is admin-only; reviewers use reviewerAction.
        $this->actingAs($this->admin)
            ->put(route('tasks.reviews.update-status', [$this->overdueTask, $review]), [
                'status' => 'Returned',
                'remarks' => 'Attach the signed mapping sheet.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('task_activity_logs', ['task_id' => $this->overdueTask->id, 'action' => 'Reviewer Status Updated']);

        $service = app(ReportService::class);
        $completion = $service->taskCompletion($this->admin, $service->filters(request(), $this->admin, 'task-completion'));
        $jamal = $completion['rows']->firstWhere('name', 'Jamal Usman');

        $this->assertSame(1, $jamal['returns']);
    }

    /**
     * Amounts render as <x-money> on the report, its print view and the PAP page.
     */
    public function test_budget_amounts_use_the_shared_money_component_on_screen_in_print_and_on_the_pap_page(): void
    {
        $allotment = '<span class="x-money" data-amount="1000000.00">₱1,000,000.00</span>';
        $unobligated = '<span class="x-money" data-amount="600000.00">₱600,000.00</span>';

        $this->actingAs($this->divisionHead)
            ->get(route('reports.generate', 'budget-utilization'))
            ->assertOk()
            ->assertSee($allotment, false)
            ->assertSee($unobligated, false);

        // The print sheet loads reports.css only, so the .x-money rules must live there too.
        $this->actingAs($this->divisionHead)
            ->get(route('reports.generate', ['type' => 'budget-utilization', 'print' => 1]))
            ->assertOk()
            ->assertSee($allotment, false)
            ->assertDontSee('css/base.css', false)
            ->assertDontSee('css/components.css', false);
        $this->assertStringContainsString('.rpt-print .x-money {', file_get_contents(public_path('css/reports.css')));
        // Same for the progress bar: shared rules in components.css, a print copy in reports.css.
        $this->assertStringContainsString('.rpt-print .rpt-bar {', file_get_contents(public_path('css/reports.css')));
        $this->assertStringContainsString('.rpt-bar {', file_get_contents(public_path('css/components.css')));

        // PAP page: amounts in cells, ORS/DV numbers with a copy button.
        $this->actingAs($this->divisionHead)
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->assertSee($allotment, false)
            ->assertSee('<span class="x-money" data-amount="400000.00">₱400,000.00</span>', false)
            ->assertSee('data-copy-value="ORS-T-0001"', false)
            ->assertSee('aria-label="Copy reference no. DV-T-0001"', false);
    }
}
