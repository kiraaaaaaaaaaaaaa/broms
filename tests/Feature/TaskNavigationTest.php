<?php

namespace Tests\Feature;

use App\Models\PapActivity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskReview;
use App\Models\TaskType;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;
use App\Services\WorkflowProgressService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Track B1 (Tasks): link-contract filters on /tasks, the ?from= origin
 * (breadcrumbs and Back), create permission, redirect after create, the
 * task page's links and Linked documents panel, My Work > Assigned to me (URL filters) and
 * My Work > Waiting for my review.
 *
 * Fixtures (ReportTestCase): Jamal Usman (Staff, ROD Assessment Section)
 * has an overdue In Progress task and a Completed task under PAP-T-001
 * (activity "Tax Caravan Cotabato"); Omar Legal (Staff, LD) has an In
 * Progress task under PAP-T-002.
 */
class TaskNavigationTest extends ReportTestCase
{
    /**
     * A user holding only the Reviewer role.
     */
    private function reviewer(): User
    {
        $user = User::factory()->create(['name' => 'Datu Omar Sinsuat']);
        $user->roles()->attach(Role::where('name', 'Reviewer')->value('id'));

        return $user->fresh();
    }

    /**
     * Sorted ids of the tasks on /tasks for $user with the $query filters.
     */
    private function listedIds(User $user, array $query): array
    {
        return $this->actingAs($user)
            ->get(route('tasks.index', $query))
            ->assertOk()
            ->viewData('tasks')
            ->pluck('id')
            ->sort()
            ->values()
            ->all();
    }

    /* ------------------------------------------------------------------
     | /tasks filters (link contract)
     * ------------------------------------------------------------------ */

    /**
     * The overdue, open, assignee, division, status, pap and search filters
     * that other pages link to return the expected fixture tasks.
     */
    public function test_task_list_filters_follow_the_link_contract(): void
    {
        $ldTask = Task::where('pap_id', $this->papLd->id)->firstOrFail();

        $this->assertSame([$this->overdueTask->id], $this->listedIds($this->admin, ['overdue' => 1, 'pap' => $this->papRod->id]));
        $this->assertSame(
            collect([$this->overdueTask->id, $ldTask->id])->sort()->values()->all(),
            $this->listedIds($this->admin, ['open' => 1])
        );
        $this->assertSame(
            collect([$this->overdueTask->id, $this->completedTask->id])->sort()->values()->all(),
            $this->listedIds($this->admin, ['assignee' => $this->staff->id])
        );
        $this->assertSame([$ldTask->id], $this->listedIds($this->admin, ['division' => $this->ids['ld']]));
        $this->assertSame([$this->completedTask->id], $this->listedIds($this->admin, ['status' => 'Completed', 'pap' => $this->papRod->id]));

        // Search also matches PAP codes, and LIKE wildcards are literal.
        $this->assertSame([$ldTask->id], $this->listedIds($this->admin, ['search' => 'PAP-T-002']));
        $this->assertSame([], $this->listedIds($this->admin, ['search' => '%']));
    }

    /**
     * Being on task_assignments (not only the primary assignee) matches the filter.
     */
    public function test_assignee_filter_includes_co_assignees(): void
    {
        DB::table('task_assignments')->insert([
            'task_id' => $this->overdueTask->id,
            'user_id' => $this->legalStaff->id,
            'assignment_role' => 'Assignee',
        ]);

        $this->assertContains($this->overdueTask->id, $this->listedIds($this->admin, ['assignee' => $this->legalStaff->id]));
    }

    public function test_filters_stay_inside_the_viewers_scope(): void
    {
        // Staff cannot widen their list with a division or assignee filter.
        $this->assertSame([], $this->listedIds($this->staff, ['division' => $this->ids['ld']]));
        $this->assertSame([], $this->listedIds($this->staff, ['assignee' => $this->legalStaff->id]));

        // Assignee options only list people on tasks the viewer can open.
        $options = $this->actingAs($this->staff)->get(route('tasks.index'))->viewData('filterOptions');
        $this->assertFalse($options['assignees']->contains('id', $this->legalStaff->id));
        $this->assertFalse($options['paps']->contains('id', $this->papLd->id));
    }

    /**
     * Each active filter shows as a removable chip, and pager links keep the filters.
     */
    public function test_filter_toolbar_chips_and_pagination_keep_the_query(): void
    {
        $response = $this->actingAs($this->admin)
            ->get(route('tasks.index', ['open' => 1, 'pap' => $this->papRod->id, 'status' => 'In Progress']))
            ->assertOk()
            ->assertSee('<form method="GET" action="'.route('tasks.index').'" class="tasks-filter"', false)
            ->assertSee('Apply')
            ->assertSee('Reset')
            ->assertSee('Status: In Progress')
            ->assertSee('PAP: PAP-T-001')
            ->assertSee('Open only');

        // Each chip removes only its own filter.
        $response->assertSee('href="'.e(route('tasks.index', ['pap' => $this->papRod->id, 'open' => 1])).'"', false)
            ->assertSee('aria-label="Remove filter Status: In Progress"', false);

        for ($i = 0; $i < 16; $i++) {
            $this->makeTask($this->papRod, $this->staff, 'Pending', now()->addDays(10));
        }

        $this->actingAs($this->admin)
            ->get(route('tasks.index', ['pap' => $this->papRod->id]))
            ->assertOk()
            ->assertSee(e(route('tasks.index', ['pap' => $this->papRod->id, 'page' => 2])), false);
    }

    /**
     * Array, non-numeric and unknown values are dropped instead of failing or narrowing the list.
     */
    public function test_malformed_filter_values_are_ignored(): void
    {
        $this->actingAs($this->admin)
            ->get('/tasks?search[]=x&status[]=Completed&assignee=abc&pap[]=1&division=-1&open=yes')
            ->assertOk()
            ->assertViewHas('tasks', fn ($tasks) => $tasks->total() === Task::count());

        $this->actingAs($this->admin)
            ->get(route('tasks.index', ['status' => 'Not a status']))
            ->assertOk()
            ->assertViewHas('filters', fn ($filters) => $filters['status'] === null);
    }

    public function test_rows_link_titles_numbers_and_pap_codes_without_view_buttons(): void
    {
        $html = $this->actingAs($this->staff)
            ->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('<a href="'.route('tasks.show', $this->overdueTask).'">'.e($this->overdueTask->title).'</a>', false)
            ->assertSee('<a href="'.route('tasks.show', $this->overdueTask).'" class="x-control-no__value">', false)
            ->assertSee('<a href="'.route('paps.show', $this->papRod).'" class="tasks-code">PAP-T-001</a>', false)
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/>\s*View\s*</', $html);
        $this->assertStringNotContainsString('confirm(', $html);
    }

    /**
     * Without paps.view the PAP code is shown but not linked.
     */
    public function test_pap_codes_are_plain_text_for_viewers_without_paps_view(): void
    {
        Role::where('name', 'Staff')->firstOrFail()->permissions()->detach(
            Permission::where('name', 'paps.view')->value('id')
        );

        $this->actingAs($this->staff->fresh())
            ->get(route('tasks.index'))
            ->assertOk()
            ->assertDontSee('href="'.route('paps.show', $this->papRod).'"', false)
            ->assertSee('<span class="tasks-code">PAP-T-001</span>', false);
    }

    /* ------------------------------------------------------------------
     | Create permission and redirect
     * ------------------------------------------------------------------ */

    /**
     * A Reviewer-only account (no tasks.create) gets no Create link and 403 on create/store.
     */
    public function test_create_is_gated_on_tasks_create(): void
    {
        $reviewer = $this->reviewer();

        $this->actingAs($reviewer)
            ->get(route('tasks.index'))
            ->assertOk()
            ->assertDontSee('href="'.route('tasks.create').'"', false);

        $this->actingAs($reviewer)->get(route('tasks.create'))->assertForbidden();
        $this->actingAs($reviewer)->post(route('tasks.store'), [])->assertForbidden();

        $this->actingAs($this->staff)
            ->get(route('tasks.index'))
            ->assertSee('href="'.route('tasks.create').'"', false);

        $this->actingAs($this->staff)->get(route('tasks.create'))->assertOk();
    }

    /**
     * The Memorandum task type with a one-step "Supervisor review" workflow
     * assigned to the supervisor.
     */
    private function taskType(): TaskType
    {
        $template = WorkflowTemplate::create([
            'name' => 'Supervisor review',
            'module' => 'tasks',
            'process_type' => 'task',
            'is_active' => true,
        ]);

        WorkflowStep::create([
            'workflow_template_id' => $template->id,
            'step_order' => 1,
            'step_name' => 'Supervisor review',
            'assignment_type' => 'user',
            'assignment_id' => $this->supervisor->id,
            'completion_rule' => 'all',
            'is_required' => true,
        ]);

        return TaskType::create([
            'title' => 'Memorandum',
            'workflow_template_id' => $template->id,
            'is_active' => true,
        ]);
    }

    /**
     * A valid ?from= origin is carried to the new task's page; a URL as origin is dropped.
     */
    public function test_store_redirects_to_the_new_task_and_keeps_its_origin(): void
    {
        $type = $this->taskType();

        $response = $this->actingAs($this->staff)->post(route('tasks.store'), [
            'pap_id' => $this->papRod->id,
            'task_type_id' => $type->id,
            'priority' => 'High',
            'assigned_users' => [$this->staff->id],
            'primary_assignee_id' => $this->staff->id,
            'from' => 'pap:'.$this->papRod->id,
        ]);

        $task = Task::latest('id')->firstOrFail();

        $response->assertRedirect(route('tasks.show', ['task' => $task->id, 'from' => 'pap:'.$this->papRod->id]))
            ->assertSessionHas('success', $task->controlNumber().' created with the Supervisor review workflow.');

        // A tampered origin is dropped.
        $this->actingAs($this->staff)->post(route('tasks.store'), [
            'pap_id' => $this->papRod->id,
            'task_type_id' => $type->id,
            'priority' => 'Normal',
            'assigned_users' => [$this->staff->id],
            'primary_assignee_id' => $this->staff->id,
            'from' => 'https://example.com',
        ])->assertRedirect(route('tasks.show', Task::latest('id')->value('id')));
    }

    /**
     * Opened from an activity, the form preselects its PAP and links Back to the activity.
     */
    public function test_create_form_keeps_the_activity_context(): void
    {
        $activityId = $this->overdueTask->pap_activity_id;

        $this->actingAs($this->staff)
            ->get(route('tasks.create', ['activity_id' => $activityId]))
            ->assertOk()
            ->assertViewHas('selectedPapId', $this->papRod->id)
            ->assertViewHas('from', 'activity:'.$activityId)
            ->assertSee('<input type="hidden" name="from" value="activity:'.$activityId.'">', false)
            ->assertSee('href="'.route('activities.show', $activityId).'"', false)
            ->assertSee('Back to Tax Caravan Cotabato')
            ->assertSee('<span class="req" aria-hidden="true">*</span>', false);
    }

    /* ------------------------------------------------------------------
     | Task page: breadcrumbs, Back, links, linked documents
     * ------------------------------------------------------------------ */

    /**
     * Without ?from= the breadcrumbs show PAPs > PAP > activity > task.
     */
    public function test_task_page_breadcrumbs_follow_the_hierarchy_without_from(): void
    {
        $task = $this->overdueTask;
        $activityId = $task->pap_activity_id;

        $this->actingAs($this->staff)
            ->get(route('tasks.show', $task))
            ->assertOk()
            ->assertSeeInOrder([
                'aria-label="Breadcrumb"',
                'href="'.route('paps.index').'">PAPs</a>',
                'href="'.route('paps.show', $this->papRod).'">PAP-T-001</a>',
                'href="'.route('activities.show', $activityId).'">Tax Caravan Cotabato</a>',
                'aria-current="page">'.$task->controlNumber().'</span>',
            ], false)
            // Back goes to the viewer's own list.
            ->assertSee('Back to Tasks assigned to me');
    }

    /**
     * ?from= (action-center, report:..., calendar) sets the breadcrumb and Back target.
     */
    public function test_from_origin_sets_breadcrumbs_and_back(): void
    {
        $task = $this->overdueTask;

        $this->actingAs($this->staff)
            ->get(route('tasks.show', ['task' => $task, 'from' => 'action-center']))
            ->assertOk()
            ->assertSee('href="'.route('my-work.reviews').'">Tasks waiting for my review</a>', false)
            ->assertSee('Back to Tasks waiting for my review');

        $this->actingAs($this->supervisor)
            ->get(route('tasks.show', ['task' => $task, 'from' => 'report:overdue-tasks']))
            ->assertOk()
            ->assertSee('href="'.route('reports.generate', 'overdue-tasks').'">Overdue Tasks</a>', false)
            ->assertSee('Back to Overdue Tasks');

        $this->actingAs($this->staff)
            ->get(route('tasks.show', ['task' => $task, 'from' => 'calendar']))
            ->assertSee('Back to Calendar');
    }

    /**
     * Unknown, malformed or out-of-scope origins fall back to the viewer's own list.
     */
    public function test_untrusted_or_out_of_scope_origins_are_ignored(): void
    {
        $task = $this->overdueTask;

        // PAP-T-002 is outside Jamal's division: no crumb links to a 403.
        $this->actingAs($this->staff)
            ->get(route('tasks.show', ['task' => $task, 'from' => 'pap:'.$this->papLd->id]))
            ->assertOk()
            ->assertDontSee('href="'.route('paps.show', $this->papLd).'"', false)
            ->assertSee('Back to Tasks assigned to me');

        // Staff cannot open reports.
        $this->actingAs($this->staff)
            ->get(route('tasks.show', ['task' => $task, 'from' => 'report:overdue-tasks']))
            ->assertOk()
            ->assertDontSee('href="'.route('reports.generate', 'overdue-tasks').'"', false);

        foreach (['javascript:alert(1)', 'https://example.com', 'report:unknown', 'pap:abc'] as $from) {
            $this->actingAs($this->staff)
                ->get(route('tasks.show', ['task' => $task, 'from' => $from]))
                ->assertOk()
                ->assertSee('Back to Tasks assigned to me');
        }

        $this->actingAs($this->staff)
            ->get(route('tasks.show', $task).'?from[]=calendar')
            ->assertOk();
    }

    /**
     * Every section tab points at an existing anchor, and actions use x-confirm
     * dialogs instead of confirm()/alert() or inline handlers.
     */
    public function test_task_page_has_jump_links_confirm_components_and_no_native_dialogs(): void
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'Pending', now()->addDays(4), $this->overdueTask->pap_activity_id);
        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 1, 'status' => 'Pending']);

        $html = $this->actingAs($this->staff)
            ->get(route('tasks.show', $task))
            ->assertOk()
            // Creator + assignee: full page, Start task through x-confirm, edit dialog.
            ->assertSee('aria-label="Task sections"', false)
            ->assertSee('action="'.route('tasks.start', $task->id).'"', false)
            ->assertSee('data-confirm-title="Start task?"', false)
            ->assertSee('data-modal-open="edit-task"', false)
            ->assertSee('<dialog id="edit-task"', false)
            ->assertSee('class="x-control-no__copy"', false)
            ->getContent();

        // The section tabs (x-tabs) link to their panels: ?tab=…#tab-…
        preg_match('/aria-label="Task sections">(.*?)<\/nav>/s', $html, $nav);
        preg_match_all('/href="[^"#]*#([a-z-]+)"/', $nav[1], $anchors);

        $this->assertNotEmpty($anchors[1]);

        foreach ($anchors[1] as $anchor) {
            $this->assertStringContainsString('id="'.$anchor.'"', $html, "Missing target for #{$anchor}");
        }

        $this->assertStringNotContainsString('confirm(', $html);
        $this->assertStringNotContainsString('alert(', $html);
        $this->assertStringNotContainsString('onclick=', $html);
        $this->assertStringNotContainsString('class="fa-regular', $html);
    }

    /**
     * The flash message appears once (from the layout), not also from the page.
     */
    public function test_task_page_flash_is_rendered_once_by_the_layout(): void
    {
        $html = $this->actingAs($this->staff)
            ->withSession(['success' => 'TSK-2026-0001 started.'])
            ->get(route('tasks.show', $this->overdueTask))
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($html, 'TSK-2026-0001 started.'));
    }

    /**
     * Inserts a Received Incoming document held by ROD and uploaded by staff;
     * $attributes overrides any column. Returns the document id.
     */
    private function insertDocument(array $attributes): int
    {
        return DB::table('documents')->insertGetId(array_merge([
            'title' => 'Letter request for tax clearance',
            'subject' => 'Letter request for tax clearance',
            'classification' => 'Incoming',
            'tracking_status' => 'Received',
            'status_changed_at' => now()->subDay(),
            'holder_type' => 'division',
            'holder_office_id' => $this->ids['ros'],
            'holder_division_id' => $this->ids['rod'],
            'uploaded_by' => $this->staff->id,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDay(),
        ], $attributes));
    }

    /**
     * Two documents linked to the task (one owned by LD) and one unlinked; staff see only the ROD one, the admin both.
     */
    public function test_linked_documents_panel_lists_only_documents_the_viewer_may_open(): void
    {
        $visible = $this->insertDocument(['document_code' => 'I-2026-11-0101', 'subject' => 'Tax mapping schedule']);
        $hidden = $this->insertDocument([
            'document_code' => 'I-2026-11-0102',
            'subject' => 'Legal opinion on the IRR',
            'uploaded_by' => $this->legalStaff->id,
            'holder_office_id' => $this->ids['odg'],
            'holder_division_id' => $this->ids['ld'],
            'owner_office_id' => $this->ids['odg'],
            'owner_division_id' => $this->ids['ld'],
        ]);
        $unlinked = $this->insertDocument(['document_code' => 'I-2026-11-0103', 'subject' => 'Unrelated memo']);

        foreach ([$visible, $hidden] as $documentId) {
            DB::table('document_links')->insert([
                'document_id' => $documentId,
                'related_type' => 'task',
                'related_id' => $this->overdueTask->id,
                'created_at' => now(),
            ]);
        }

        $this->actingAs($this->staff)
            ->get(route('tasks.show', $this->overdueTask))
            ->assertOk()
            ->assertSee('id="linked-documents"', false)
            ->assertSee('href="'.route('documents.show', $visible).'"', false)
            ->assertSee('Tax mapping schedule')
            ->assertDontSee('Legal opinion on the IRR')
            ->assertDontSee('Unrelated memo');

        $this->actingAs($this->admin)
            ->get(route('tasks.show', $this->overdueTask))
            ->assertOk()
            ->assertSee('Legal opinion on the IRR')
            ->assertSee('I-2026-11-0102');
    }

    public function test_task_page_links_pap_and_activity_with_permission_checks(): void
    {
        $this->actingAs($this->staff)
            ->get(route('tasks.show', $this->overdueTask))
            ->assertOk()
            ->assertSee('<a href="'.route('paps.show', $this->papRod).'" class="tasks-code">PAP-T-001</a>', false)
            ->assertSee('<a href="'.route('activities.show', $this->overdueTask->pap_activity_id).'">Tax Caravan Cotabato</a>', false);

        // A reviewer without paps.view can open the task but not the PAP.
        Role::where('name', 'Reviewer')->firstOrFail()->permissions()->detach(
            Permission::where('name', 'paps.view')->value('id')
        );
        $reviewer = $this->reviewer();
        $ldTask = Task::where('pap_id', $this->papLd->id)->firstOrFail();
        TaskReview::create(['task_id' => $ldTask->id, 'reviewer_id' => $reviewer->id, 'review_order' => 1, 'status' => 'Pending']);

        $this->actingAs($reviewer)
            ->get(route('tasks.show', $ldTask))
            ->assertOk()
            ->assertDontSee('href="'.route('paps.show', $this->papLd).'"', false)
            ->assertDontSee('href="'.route('paps.index').'">PAPs</a>', false)
            ->assertSee('Back to Tasks waiting for my review');

        $this->actingAs($reviewer)->get(route('paps.show', $this->papLd))->assertForbidden();
    }

    /* ------------------------------------------------------------------
     | My Work > Assigned to me (formerly My Tasks)
     * ------------------------------------------------------------------ */

    /**
     * View tabs and status chips are plain links, and statuses outside the
     * default open view (Cancelled) can still be reached.
     */
    public function test_my_tasks_filters_are_links_and_reach_on_hold_and_cancelled(): void
    {
        $onHold = $this->makeTask($this->papRod, $this->staff, 'On Hold', now()->addDays(3));
        $cancelled = $this->makeTask($this->papRod, $this->staff, 'Cancelled', now()->addDays(3));

        $html = $this->actingAs($this->staff)
            ->get(route('my-work.tasks'))
            ->assertOk()
            // Default view: open (On Hold counts as open), soonest due first.
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->all() === [$this->overdueTask->id, $onHold->id])
            ->assertSee('href="'.e(route('my-work.tasks', ['view' => 'all', 'status' => 'Cancelled'])).'"', false)
            ->assertSee('href="'.e(route('my-work.tasks', ['view' => 'all', 'status' => 'On Hold'])).'"', false)
            ->assertSee('href="'.route('my-work.tasks', ['view' => 'overdue']).'"', false)
            ->assertSee('href="'.e(route('tasks.show', ['task' => $this->overdueTask, 'from' => 'my-tasks'])).'"', false)
            ->getContent();

        $this->assertStringNotContainsString('mytasks-filter', $html);
        $this->assertStringNotContainsString('data-filter=', $html);

        $this->actingAs($this->staff)
            ->get(route('my-work.tasks', ['view' => 'all', 'status' => 'Cancelled']))
            ->assertOk()
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->all() === [$cancelled->id]);

        $this->actingAs($this->staff)
            ->get(route('my-work.tasks', ['view' => 'overdue']))
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->all() === [$this->overdueTask->id]);

        $this->actingAs($this->staff)
            ->get(route('my-work.tasks', ['view' => 'completed']))
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->all() === [$this->completedTask->id]);

        // Unknown values fall back to the open view.
        $this->actingAs($this->staff)
            ->get('/my-work/tasks?view[]=x&status=Nope')
            ->assertOk()
            ->assertViewHas('view', 'open')
            ->assertViewHas('status', null);
    }

    /**
     * The progress bar matches WorkflowProgressService::progressDetail().
     */
    public function test_my_tasks_progress_uses_the_shared_definition(): void
    {
        $workflow = app(WorkflowProgressService::class);
        $detail = $workflow->progressDetail($this->completedTask->fresh());

        // A completed task without workflow steps is 100% everywhere.
        $this->assertSame(100, $detail['percent']);

        $this->actingAs($this->staff)
            ->get(route('my-work.tasks', ['view' => 'completed']))
            ->assertOk()
            ->assertSee('aria-valuenow="'.$detail['percent'].'"', false)
            ->assertSee('style="width: '.$detail['percent'].'%"', false)
            ->assertSee('No steps');
    }

    /**
     * Chips use the status name ("For Revision"), not the "Returned" wording.
     */
    public function test_my_tasks_status_chips_use_the_status_name(): void
    {
        $this->makeTask($this->papRod, $this->staff, 'For Revision', now()->addDays(3));

        $html = $this->actingAs($this->staff)
            ->get(route('my-work.tasks', ['view' => 'all', 'status' => 'For Revision']))
            ->assertOk()
            ->assertSee('For Revision: 1 task')
            // The page-meta item keeps the plain-language wording.
            ->assertSee('returned to you')
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/class="tasks-status-chip[^"]*"[^>]*>\s*(<[^>]+>\s*)*Returned\b/', $html);
    }

    /**
     * Back labels are cut to 28 characters, with the full name in the title attribute.
     */
    public function test_long_back_labels_are_truncated_with_the_full_name_in_the_title(): void
    {
        $activityId = $this->overdueTask->pap_activity_id;
        $longTitle = 'Tax Caravan Cotabato and Maguindanao del Norte Municipalities';
        PapActivity::whereKey($activityId)->update(['title' => $longTitle]);
        $short = Str::limit($longTitle, 28);

        $html = $this->actingAs($this->staff)
            ->get(route('tasks.show', ['task' => $this->overdueTask, 'from' => 'activity:'.$activityId]))
            ->assertOk()
            ->assertSee('title="Back to '.$longTitle.'"', false)
            ->assertSee('Back to '.$short, false)
            ->getContent();

        $this->assertStringNotContainsString('task-show-page', $html);
        $this->assertStringContainsString('class="tasks-ui tasks-ui--show"', $html);

        $this->actingAs($this->staff)
            ->get(route('tasks.create', ['activity_id' => $activityId]))
            ->assertOk()
            ->assertSee('title="Back to '.$longTitle.'"', false)
            ->assertSee('Back to '.$short, false);
    }

    /**
     * 18 tasks (2 fixtures + 16 added) at the default 10 per page; pager links keep view=all.
     */
    public function test_my_tasks_paginates_with_the_query_string(): void
    {
        for ($i = 0; $i < 16; $i++) {
            $this->makeTask($this->papRod, $this->staff, 'Pending', now()->addDays(20 + $i));
        }

        $this->actingAs($this->staff)
            ->get(route('my-work.tasks', ['view' => 'all']))
            ->assertOk()
            // 10 rows per page by default (Controller::DEFAULT_PER_PAGE).
            ->assertViewHas('tasks', fn ($tasks) => $tasks->count() === 10 && $tasks->total() === 18)
            ->assertSee(e(route('my-work.tasks', ['view' => 'all', 'page' => 2])), false);
    }

    /**
     * A task whose assigned_to is the user but with no task_assignments row for them still appears.
     */
    public function test_my_tasks_includes_tasks_where_the_user_is_only_primary_assignee(): void
    {
        $task = $this->makeTask($this->papRod, $this->supervisor, 'In Progress', now()->addDays(2));
        $task->update(['assigned_to' => $this->staff->id]);

        $this->actingAs($this->staff)
            ->get(route('my-work.tasks'))
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->contains($task->id));
    }

    /* ------------------------------------------------------------------
     | My Work > Waiting for my review (formerly the Action Center)
     * ------------------------------------------------------------------ */

    /**
     * A review forwarded to the supervisor shows its TSK control number and links to the task's reviewers section.
     */
    public function test_action_center_lists_control_numbers_and_links(): void
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'For Review', now()->addDays(2));
        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 1, 'status' => 'Pending']);
        TaskActivityLog::create([
            'task_id' => $task->id,
            'user_id' => $this->staff->id,
            'action' => 'Workflow Group Forwarded',
            'details' => ['review_order' => 1],
        ]);

        $this->actingAs($this->supervisor)
            ->get(route('my-work.reviews'))
            ->assertOk()
            ->assertSee($task->controlNumber())
            ->assertDontSee('TASK-'.str_pad((string) $task->id, 4, '0', STR_PAD_LEFT))
            ->assertSee('href="'.e(route('tasks.show', ['task' => $task, 'from' => 'action-center'])).'#task-reviewers"', false)
            ->assertSee('<a href="'.route('paps.show', $this->papRod).'" class="tasks-code">PAP-T-001</a>', false)
            ->assertDontSee('Review Task');
    }

    public function test_action_center_empty_state_offers_a_next_step(): void
    {
        $this->actingAs($this->staff)
            ->get(route('my-work.reviews'))
            ->assertOk()
            ->assertSee('Nothing is waiting on your review')
            ->assertSee('<a href="'.route('tasks.index').'" class="x-empty__action x-empty__link">Go to tasks</a>', false);
    }
}
