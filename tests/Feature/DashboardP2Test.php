<?php

namespace Tests\Feature;

use App\Models\BudgetAllocation;
use App\Models\BudgetTransaction;
use App\Models\GoogleDriveSetting;
use App\Models\PapActivity;
use App\Models\Task;
use App\Models\TaskType;
use App\Models\User;
use App\Services\DashboardMetrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * P2 dashboards: admin system console, sector per-division comparison and
 * approvals queue, division readiness grid (by task type) and workload by
 * section, activity visibility and soft-deleted tasks.
 *
 * Fixtures: ReportTestCase. ROS sector holds only ROD; PAP-T-001 (ROD)
 * has a ₱1,000,000.00 line with ₱400,000.00 obligated, one completed and
 * one overdue task.
 */
class DashboardP2Test extends ReportTestCase
{
    /**
     * Inserts an incoming document held by ROD, last moved 6 days ago, and
     * returns its id; $attributes override the defaults (for example a
     * recent status_changed_at to make it not overdue).
     */
    private function insertDocument(array $attributes): int
    {
        return DB::table('documents')->insertGetId(array_merge([
            'title' => 'Letter request for tax clearance',
            'subject' => 'Letter request for tax clearance',
            'classification' => 'Incoming',
            'tracking_status' => 'Routed',
            'status_changed_at' => now()->subDays(6),
            'holder_type' => 'division',
            'holder_office_id' => $this->ids['ros'],
            'holder_division_id' => $this->ids['rod'],
            'uploaded_by' => $this->admin->id,
            'created_at' => now()->subDays(7),
            'updated_at' => now()->subDays(6),
        ], $attributes));
    }

    /**
     * Creates the four task types the readiness grid maps to columns
     * (Concept Note, APF, Memorandum, PAR) plus Travel Order, which has no
     * column.
     *
     * @return array<string, int> task type id by title
     */
    private function readinessTypes(): array
    {
        $types = [];

        foreach (['Concept Note', 'Activity Proposal Form (APF)', 'Memorandum', 'Post-Activity Report (PAR)', 'Travel Order'] as $title) {
            $types[$title] = TaskType::create(['title' => $title, 'is_active' => true])->id;
        }

        return $types;
    }

    /* ------------------------------------------------------------------
     | Administrator
     * ------------------------------------------------------------------ */

    public function test_admin_console_shows_drive_not_connected_with_connect_link(): void
    {
        // One overdue document, one failed job, one inactive user and one user without a role; Drive is not connected.
        $this->insertDocument(['document_code' => 'I-2026-11-0001']);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'RuntimeException: test',
            'failed_at' => now(),
        ]);
        $this->staff->update(['is_active' => false]);
        User::factory()->create(['name' => 'No Role Yet', 'is_active' => true]);

        $console = app(DashboardMetrics::class)->systemConsole();

        $this->assertFalse($console['drive']['connected']);
        $this->assertSame(1, $console['documents_overdue']);
        $this->assertSame(1, $console['failed_jobs']);
        $this->assertSame(1, $console['users']['inactive']);
        $this->assertSame(1, $console['users']['without_role']);

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('System console')
            ->assertSee('data-drive="not-connected"', false)
            ->assertSee('Not connected')
            ->assertSee('href="'.route('google.drive.connect').'"', false)
            ->assertSee('Connect Google Drive')
            // Drive outranks the failed job and the overdue task in the strip.
            ->assertSee('<a href="'.route('google.drive.connect').'" class="dash-context-action">', false)
            ->assertDontSee('Nothing is waiting for you')
            ->assertSee('href="'.e(route('users.index', ['role_id' => 'none'])).'"', false)
            ->assertSee('1 without a role')
            ->assertSee('Failed background jobs')
            // Plain admin guidance, no command-line instruction.
            ->assertSee('ask the system maintainer to retry the failed jobs')
            ->assertDontSee('artisan')
            ->assertDontSee('<code>', false)
            ->assertSee('Recent activity')
            // admin dashboard keeps the context strip, no banner
            ->assertSee('class="dash-context"', false)
            ->assertDontSee('welcome-banner', false);
    }

    public function test_admin_console_shows_connected_drive_account(): void
    {
        // A connected Drive account plus one failed job, which then leads the context strip.
        GoogleDriveSetting::create([
            'connected_by' => $this->admin->id,
            'google_email' => 'bro.records@example.org',
            'access_token' => json_encode(['access_token' => 'x']),
            'refresh_token' => 'refresh-token-value',
            'expires_at' => now()->addHour(),
            'root_folder_id' => 'root-folder-id',
            'connected_at' => now()->subDay(),
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'RuntimeException: test',
            'failed_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-drive="connected"', false)
            ->assertSee('bro.records@example.org')
            ->assertSee('Root folder set')
            ->assertSee('last token refresh')
            ->assertDontSee('Connect Google Drive')
            ->assertDontSee('Google Drive not connected')
            ->assertSeeInOrder(['class="dash-context-action"', '1 failed background job'], false);
    }

    // Document "view" log rows are left out; edits and task log rows are listed newest first.
    public function test_admin_recent_activity_lists_task_logs_and_document_edits_only(): void
    {
        DB::table('task_activity_logs')->insert([
            'task_id' => $this->overdueTask->id,
            'user_id' => $this->staff->id,
            'action' => 'Submitted for Review',
            'details' => json_encode([]),
            'created_at' => now()->subMinutes(5),
        ]);
        $docId = $this->insertDocument(['document_code' => 'I-2026-11-0042', 'tracking_status' => 'Filed']);
        DB::table('document_access_logs')->insert([
            ['document_id' => $docId, 'user_id' => $this->admin->id, 'action' => 'update', 'changes' => json_encode([]), 'created_at' => now()->subMinutes(2)],
            ['document_id' => $docId, 'user_id' => $this->admin->id, 'action' => 'view', 'changes' => null, 'created_at' => now()->subMinute()],
        ]);

        $recent = app(DashboardMetrics::class)->recentActivity(10);

        $this->assertCount(2, $recent);
        $this->assertSame('Edited details', $recent[0]['action']);
        $this->assertSame('I-2026-11-0042', $recent[0]['label']);
        $this->assertSame('Submitted for Review', $recent[1]['action']);
        $this->assertSame(DashboardMetrics::taskControlNo($this->overdueTask), $recent[1]['label']);

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('I-2026-11-0042')
            ->assertDontSee('Opened record');
    }

    /* ------------------------------------------------------------------
     | Sector Head
     * ------------------------------------------------------------------ */

    public function test_sector_comparison_numbers_match_fixture(): void
    {
        // One overdue document held in ROD, one fresh one (not overdue),
        // one overdue in Legal Division (other sector).
        $this->insertDocument(['document_code' => 'I-2026-11-0001']);
        $this->insertDocument(['document_code' => 'I-2026-11-0002', 'status_changed_at' => now()->subDay()]);
        $this->insertDocument(['document_code' => 'I-2026-11-0003', 'holder_division_id' => $this->ids['ld'], 'holder_office_id' => $this->ids['odg']]);

        $response = $this->actingAs($this->sectorHead)->get(route('dashboard'))->assertOk();

        $comparison = $response->viewData('divisionComparison');
        $rows = $comparison['rows'];

        $this->assertCount(1, $rows);
        $rod = $rows->first();
        $this->assertSame('Revenue Operations Division', $rod['name']);
        $this->assertSame(1, $rod['paps']);
        $this->assertSame(1000000.0, $rod['allotment']);
        $this->assertSame(400000.0, $rod['obligations']);
        $this->assertSame(40.0, $rod['utilization']);
        $this->assertSame(1, $rod['open']);
        $this->assertSame(1, $rod['overdue']);
        $this->assertSame(1, $rod['documents_overdue']);
        $this->assertNotNull($rod['physical']);

        $response
            ->assertSee('Divisions side by side')
            ->assertSee('₱1,000,000.00', false)
            ->assertSee('₱400,000.00', false)
            ->assertSee('40.0%')
            ->assertDontSee('dash-meter--over', false)
            ->assertSee('Documents overdue')
            ->assertSee('class="dash-context"', false)
            ->assertDontSee('Legal Division');
    }

    public function test_sector_comparison_flags_over_obligation_in_row_and_total(): void
    {
        // ROD obligates ₱1,200,000.00 against a ₱1,000,000.00 allotment.
        $line = BudgetAllocation::where('pap_id', $this->papRod->id)->firstOrFail();
        BudgetTransaction::create(['budget_allocation_id' => $line->id, 'pap_id' => $this->papRod->id, 'type' => 'Obligation', 'transaction_date' => now()->subDays(3)->toDateString(), 'reference_no' => 'ORS-T-0002', 'amount' => 800000]);
        $line->recalculateTotals();

        // A second division in the sector so the total row shows.
        DB::table('divisions')->insert(['office_id' => $this->ids['ros'], 'code' => 'TSD', 'name' => 'Taxpayer Service Division', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->actingAs($this->sectorHead)->get(route('dashboard'))->assertOk();

        $comparison = $response->viewData('divisionComparison');
        $rod = $comparison['rows']->firstWhere('code', 'ROD');
        $this->assertSame(1200000.0, $rod['obligations']);
        $this->assertSame(120.0, $rod['utilization']);
        $this->assertSame(120.0, $comparison['totals']['utilization']);

        $html = $response->getContent();
        $this->assertSame(2, substr_count($html, 'dash-meter--over'), 'row and sector total are both flagged');
        $this->assertStringContainsString('<span class="dash-num--danger">120.0%</span>', $html);
        $response->assertSee('Obligations exceed allotment');
    }

    public function test_sector_head_approvals_queue_lists_reviews_in_the_active_group(): void
    {
        // The overdue task is For Review: the Supervisor's first review is done and the
        // workflow has been forwarded to group 2, where the Sector Head's review is pending.
        $forReview = DB::table('task_statuses')->where('name', 'For Review')->value('id');
        $this->overdueTask->update(['status_id' => $forReview]);

        DB::table('task_reviews')->insert([
            ['task_id' => $this->overdueTask->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 1, 'status' => 'Completed', 'created_at' => now(), 'updated_at' => now()],
            ['task_id' => $this->overdueTask->id, 'reviewer_id' => $this->sectorHead->id, 'review_order' => 2, 'status' => 'Pending', 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('task_activity_logs')->insert([
            'task_id' => $this->overdueTask->id,
            'user_id' => $this->staff->id,
            'action' => 'Workflow Group Forwarded',
            'details' => json_encode(['review_order' => 2]),
            'created_at' => now(),
        ]);

        $this->actingAs($this->sectorHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Approvals queue')
            ->assertSee($this->overdueTask->title)
            ->assertSee(DashboardMetrics::taskControlNo($this->overdueTask))
            ->assertDontSee('No task is waiting for your approval.');
    }

    public function test_sector_head_empty_approvals_queue(): void
    {
        $this->actingAs($this->sectorHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Approvals queue')
            ->assertSee('No task is waiting for your approval.');
    }

    /* ------------------------------------------------------------------
     | Division Head
     * ------------------------------------------------------------------ */

    public function test_readiness_grid_uses_task_types_not_titles(): void
    {
        $types = $this->readinessTypes();
        $activity = PapActivity::where('title', 'Tax Caravan Cotabato')->firstOrFail();

        // Title says "Concept Note" but the type is Memorandum: goes to Memo.
        $memo = $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->addDays(4), $activity->id);
        $memo->update(['title' => 'Concept Note for the caravan (memo copy)', 'task_type_id' => $types['Memorandum']]);

        // No hint in the title, type Concept Note.
        $concept = $this->makeTask($this->papRod, $this->staff, 'Completed', now()->addDays(2), $activity->id);
        $concept->update(['title' => 'Caravan planning paper', 'task_type_id' => $types['Concept Note']]);

        // A type outside the grid, with "PAR" in the title: ignored.
        $other = $this->makeTask($this->papRod, $this->staff, 'Pending', now()->addDays(6), $activity->id);
        $other->update(['title' => 'PAR travel order', 'task_type_id' => $types['Travel Order']]);

        $metrics = app(DashboardMetrics::class);
        $map = $metrics->readinessTypeMap();
        $this->assertSame('concept_note', $map[$types['Concept Note']]);
        $this->assertSame('apf', $map[$types['Activity Proposal Form (APF)']]);
        $this->assertSame('memo', $map[$types['Memorandum']]);
        $this->assertSame('par', $map[$types['Post-Activity Report (PAR)']]);
        $this->assertArrayNotHasKey($types['Travel Order'], $map);

        $row = $metrics->documentReadiness(PapActivity::query()->whereKey($activity->id), $this->divisionHead)->first();

        $this->assertSame($concept->id, $row['categories']['concept_note']['id']);
        $this->assertSame('Completed', $row['categories']['concept_note']['status']);
        $this->assertSame($memo->id, $row['categories']['memo']['id']);
        $this->assertNull($row['categories']['apf']);
        $this->assertNull($row['categories']['par']);
        $this->assertSame(1, $row['ready']);
        $this->assertTrue($row['categories']['memo']['can_open']);

        // Someone outside the division gets the number without a link.
        $outside = $metrics->documentReadiness(PapActivity::query()->whereKey($activity->id), $this->legalStaff)->first();
        $this->assertFalse($outside['categories']['memo']['can_open']);

        $this->actingAs($this->divisionHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Document readiness')
            ->assertSee('<a href="'.route('tasks.show', $memo->id).'" class="x-control-no__value">'.DashboardMetrics::taskControlNo($memo).'</a>', false)
            ->assertSee('No APF task yet')
            ->assertSee('class="dash-context"', false);
    }

    public function test_readiness_grid_is_limited_on_office_and_sector_dashboards_only(): void
    {
        $types = $this->readinessTypes();

        // 15 more ROD activities on top of the fixture's caravan (started
        // 20 days ago): two start in 2 days, twelve start 10 to 21 days
        // out, one started 60 days ago. 16 in all.
        $soon = PapActivity::create(['pap_id' => $this->papRod->id, 'title' => 'Tax Mapping Datu Odin Sinsuat', 'start_date' => now()->addDays(2)->toDateString(), 'end_date' => now()->addDays(3)->toDateString(), 'status' => 'Planned']);
        foreach (range(10, 21) as $day) {
            PapActivity::create(['pap_id' => $this->papRod->id, 'title' => 'RPT Billing Drive day '.$day, 'start_date' => now()->addDays($day)->toDateString(), 'end_date' => now()->addDays($day)->toDateString(), 'status' => 'Planned']);
        }
        PapActivity::create(['pap_id' => $this->papRod->id, 'title' => 'Old Orientation Marawi', 'start_date' => now()->subDays(60)->toDateString(), 'end_date' => now()->subDays(59)->toDateString(), 'status' => 'Completed']);

        // Same start date as $soon, but one readiness column is done, so
        // $soon (none done) comes first.
        $tie = PapActivity::create(['pap_id' => $this->papRod->id, 'title' => 'Tax Mapping Upi', 'start_date' => now()->addDays(2)->toDateString(), 'end_date' => now()->addDays(3)->toDateString(), 'status' => 'Planned']);
        $done = $this->makeTask($this->papRod, $this->staff, 'Completed', now()->addDay(), $tie->id, now());
        $done->update(['task_type_id' => $types['Concept Note']]);

        $metrics = app(DashboardMetrics::class);
        $rows = $metrics->documentReadiness(PapActivity::query(), $this->admin, 12);

        $this->assertCount(12, $rows);
        $this->assertSame(16, $metrics->readinessActivityCount(PapActivity::query()));
        $this->assertSame($soon->id, $rows[0]['activity_id']);
        $this->assertSame($tie->id, $rows[1]['activity_id']);
        $this->assertSame(1, $rows[1]['ready']);
        $this->assertNotContains('Old Orientation Marawi', $rows->pluck('activity_title')->all());

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('12 of 16 activities')
            ->assertSee('<a class="dash-more-link" href="'.route('activities.index').'">4 more activities in Activities</a>', false);

        // The sector dashboard is capped at 12 too.
        $sector = $this->actingAs($this->sectorHead)->get(route('dashboard'))->assertOk();
        $this->assertCount(12, $sector->viewData('taskOverview'));
        $this->assertSame(16, $sector->viewData('taskOverviewTotal'));

        // The division dashboard keeps every activity.
        $division = $this->actingAs($this->divisionHead)->get(route('dashboard'))->assertOk();
        $this->assertCount(16, $division->viewData('taskOverview'));
        $division->assertDontSee('more activities in Activities');
    }

    public function test_division_head_sees_staff_workload_grouped_by_section(): void
    {
        // A ROD staff member with no section, who lands in the "No section assigned" group.
        $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Bai Unsectioned');

        $response = $this->actingAs($this->divisionHead)->get(route('dashboard'))->assertOk();

        $groups = $response->viewData('staffBySection');
        $this->assertSame(['Assessment Section', 'No section assigned'], $groups->pluck('section')->all());
        $this->assertSame(1, $groups[0]['totals']['overdue']);

        $response
            ->assertSee('Staff workload by section')
            ->assertSeeInOrder(['Assessment Section', 'Jamal Usman', 'No section assigned', 'Bai Unsectioned']);
    }

    /* ------------------------------------------------------------------
     | Visibility and soft deletes
     * ------------------------------------------------------------------ */

    public function test_reviewer_history_skips_soft_deleted_tasks_and_outside_activities(): void
    {
        $reviewer = $this->makeUser('Reviewer', $this->ids['ros'], $this->ids['rod'], null, 'Rasul Reviewer');

        // Two completed tasks the reviewer reviewed; one of them is then soft-deleted.
        $kept = $this->makeTask($this->papRod, $this->staff, 'Completed', now()->subDays(3));
        $kept->update(['title' => 'Kept reviewed task']);
        $deleted = $this->makeTask($this->papRod, $this->staff, 'Completed', now()->subDays(3));
        $deleted->update(['title' => 'Deleted reviewed task']);

        foreach ([$kept, $deleted] as $task) {
            DB::table('task_reviews')->insert([
                'task_id' => $task->id, 'reviewer_id' => $reviewer->id, 'review_order' => 1,
                'status' => 'Completed', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $deleted->delete();

        // Legal Division activity with a task this reviewer reviews: outside the PAP scope.
        $legalActivity = PapActivity::create([
            'pap_id' => $this->papLd->id,
            'title' => 'IRR consultation Cotabato',
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(4)->toDateString(),
            'status' => 'Planned',
        ]);
        $legalTask = $this->makeTask($this->papLd, $this->legalStaff, 'In Progress', now()->addDays(4), $legalActivity->id);
        DB::table('task_reviews')->insert([
            'task_id' => $legalTask->id, 'reviewer_id' => $reviewer->id, 'review_order' => 1,
            'status' => 'Pending', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($reviewer)->get(route('dashboard'))->assertOk();

        $this->assertSame(1, $response->viewData('finishedThisYear'));

        $response
            ->assertSee('Kept reviewed task')
            ->assertDontSee('Deleted reviewed task');

        // Reviewing a task opens its PAP (PapScope), so the activity is listed,
        // and every listed activity is one the reviewer may open.
        $upcoming = $response->viewData('upcomingActivities');
        $this->assertTrue($upcoming->contains('id', $legalActivity->id));
        $visibleIds = PapActivity::query()->visibleTo($reviewer)->pluck('id')->all();
        $this->assertSame([], array_values(array_diff($upcoming->pluck('id')->all(), $visibleIds)));
    }

    // Each banner selector either has no gradient in its CSS block, or was removed and no view uses the class.
    public function test_no_dashboard_uses_a_gradient_banner(): void
    {
        $css = $this->coreCss();

        foreach (['.fy-current-card', '.pap-detail-header', '.dash-context'] as $selector) {
            $start = strpos($css, $selector.' {');
            if ($start === false) {
                // Pruned from legacy.css because no page uses the class any more.
                $this->assertDoesNotMatchRegularExpression(
                    '/class="[^"]*\b'.preg_quote(ltrim($selector, '.'), '/').'\b/',
                    implode("\n", array_map(fn ($f) => $f->getContents(), File::allFiles(resource_path('views')))),
                    $selector
                );

                continue;
            }
            $block = substr($css, $start, strpos($css, '}', $start) - $start);
            $this->assertStringNotContainsString('gradient', $block, $selector);
        }
    }

    // The toggle's checkbox must stay focusable (not display: none) and show a focus ring on its slider.
    public function test_calendar_task_toggle_input_is_not_display_none(): void
    {
        $css = $this->coreCss();
        $start = strpos($css, '.calendar-task-toggle input {');
        $block = substr($css, $start, strpos($css, '}', $start) - $start);

        $this->assertStringNotContainsString('display: none', $block);
        $this->assertStringContainsString('.calendar-task-toggle input:focus-visible + .calendar-toggle-slider', $css);
    }
}
