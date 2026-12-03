<?php

namespace Tests\Feature;

/**
 * Each role lands on its own dashboard, and the dashboards use the shared
 * components (<x-control-no> for PAP codes, <x-empty> for empty panels).
 * Fixtures: ReportTestCase (ROS sector, ROD division, Assessment Section,
 * PAP-T-001 with one overdue task).
 */
class DashboardRoleTest extends ReportTestCase
{
    public function test_admin_gets_office_overview(): void
    {
        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Office overview')
            ->assertSee('Tasks across the office')
            ->assertSee('PAP implementation')
            // PAP code as a copyable link to the PAP
            ->assertSee('aria-label="Copy PAP code PAP-T-001"', false)
            ->assertSee('class="x-control-no__value">PAP-T-001</a>', false);
    }

    public function test_sector_head_gets_division_comparison(): void
    {
        $this->actingAs($this->sectorHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Sector overview')
            ->assertSee('Divisions side by side')
            ->assertSee('Revenue Operations Division')
            ->assertSee('Approvals queue')
            ->assertDontSee('Legal Division');
    }

    public function test_division_head_gets_division_overview_with_document_readiness(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Division overview')
            ->assertSee('Document readiness')
            ->assertSee('Concept Note')
            ->assertSee('PAP-T-001')
            ->assertDontSee('PAP-T-002')
            // Nothing in review in the fixtures: shared empty state
            ->assertSee('<p class="x-empty__title">Nothing in review</p>', false)
            // Review queue: short fixed title, the caller's sentence as the body
            ->assertSee('<p class="x-empty__title">Nothing to review</p>', false)
            ->assertSee('<p class="x-empty__body">No task is waiting for your review.</p>', false)
            ->assertDontSee('<p class="x-empty__title">No task is waiting for your review.</p>', false);
    }

    public function test_supervisor_gets_section_overview(): void
    {
        $this->actingAs($this->supervisor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Section overview')
            ->assertSee('Assessment Section');
    }

    public function test_reviewer_gets_review_overview(): void
    {
        $reviewer = $this->makeUser('Reviewer', $this->ids['ros'], $this->ids['rod'], null, 'Rasul Reviewer');

        $this->actingAs($reviewer)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Review overview')
            ->assertSee('<p class="x-empty__title">No finished reviews yet</p>', false);
    }

    public function test_staff_gets_my_work(): void
    {
        // Staff see none of the managers' overview panels.
        $this->actingAs($this->staff)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Office overview')
            ->assertDontSee('Divisions side by side');
    }

    public function test_overdue_panel_lists_the_overdue_task_not_the_empty_state(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($this->overdueTask->title)
            ->assertDontSee('No active division task is past its due date.');
    }

    public function test_every_dashboard_has_exactly_one_h1(): void
    {
        $reviewer = $this->makeUser('Reviewer', $this->ids['ros'], $this->ids['rod'], null, 'Rasul Reviewer');

        $cases = [
            'Office overview' => $this->admin,
            'Sector overview' => $this->sectorHead,
            'Division overview' => $this->divisionHead,
            'Section overview' => $this->supervisor,
            'Review overview' => $reviewer,
        ];

        foreach ($cases as $title => $user) {
            $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

            $this->assertSame(1, preg_match_all('/<h1\b/', $html), $title.' renders one <h1>');
            $this->assertMatchesRegularExpression('/<h1 class="x-page-header__title">\s*'.preg_quote($title, '/').'\s*<\/h1>/', $html, $title);
        }

        // Staff land on My Work, whose own <x-page-header> owns the one <h1>.
        $html = $this->actingAs($this->staff)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(1, preg_match_all('/<h1\b/', $html), 'My Work renders one <h1>');
    }

    public function test_dashboard_queues_use_the_shared_task_queue_and_status_pill(): void
    {
        $html = $this->actingAs($this->divisionHead)->get(route('dashboard'))->assertOk()->getContent();

        // Overdue panel row: link to the task, PAP code, assignee, shared <x-status> pill.
        $this->assertStringContainsString('<a href="'.route('tasks.show', $this->overdueTask->id).'" class="dash-queue-item">', $html);
        $this->assertStringContainsString('class="x-status x-status--progress" data-status="In Progress"', $html);
        $this->assertStringContainsString('<span>'.e($this->staff->name).'</span>', $html);
        // One PAP implementation table, without a Division column on the division dashboard.
        $this->assertSame(1, substr_count($html, '>PAP implementation<'));
    }
}
