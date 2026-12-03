<?php

namespace Tests\Feature;

use App\Models\PapActivity;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskType;
use App\Models\User;
use App\Models\WorkflowStep;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateAssignee;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;

/**
 * Plan Step 15: the task creation flow.
 *
 *   - "What kind of task?": General (no PAP / activity) or PAP-based.
 *   - PAP-based needs a PAP the user can see (PapScope) and an activity of
 *     that PAP; General clears both.
 *   - Every active task type is listed; a type without a workflow takes a
 *     chosen workflow, and "Use this workflow for all future … tasks" tags
 *     the type only for people who may edit task types.
 *   - Workflow preview endpoints are authorized.
 *   - General tasks are visible to the people on them, the creator's
 *     Division Head and admins only, and every page renders without a PAP.
 *
 * Fixtures (ReportTestCase): Jamal Usman (Staff, ROD / Assessment Section)
 * holds tasks under PAP-T-001 (ROD); Omar Legal (Staff, LD) under PAP-T-002.
 */
class TaskCreationFlowTest extends ReportTestCase
{
    private WorkflowTemplate $supervisorReview;

    private TaskType $memo;

    /**
     * Adds the "Supervisor review" workflow (one stage, reviewer: Norhaya) and
     * the active Memorandum task type that uses it.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->supervisorReview = $this->workflow('Supervisor review', $this->supervisor);

        $this->memo = TaskType::create([
            'title' => 'Memorandum',
            'workflow_template_id' => $this->supervisorReview->id,
            'is_active' => true,
        ]);
    }

    /** A Task workflow (active unless $active is false) with one required review stage assigned to $reviewer. */
    private function workflow(string $name, User $reviewer, bool $active = true): WorkflowTemplate
    {
        $template = WorkflowTemplate::create([
            'name' => $name,
            'process_type' => 'task',
            'version' => 1,
            'is_active' => $active,
        ]);

        $step = WorkflowStep::create([
            'workflow_template_id' => $template->id,
            'step_order' => 1,
            'step_name' => $name.' stage',
            'action_type' => 'review',
            'completion_rule' => 'all',
            'is_required' => true,
        ]);

        WorkflowTemplateAssignee::create([
            'workflow_template_step_id' => $step->id,
            'assignment_type' => 'user',
            'assignment_id' => $reviewer->id,
            'review_order' => 1,
        ]);

        return $template;
    }

    /**
     * A user holding only the Reviewer role.
     */
    private function reviewerOnly(): User
    {
        $user = User::factory()->create(['name' => 'Rhea Reviewer']);
        $user->roles()->attach(Role::where('name', 'Reviewer')->value('id'));

        return $user->fresh();
    }

    /**
     * Valid tasks.store input: a PAP-based Memorandum under PAP-T-001 assigned
     * to Jamal (staff); $overrides replaces or adds fields.
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'kind' => 'pap',
            'pap_id' => $this->papRod->id,
            'task_type_id' => $this->memo->id,
            'priority' => 'Normal',
            'assigned_users' => [$this->staff->id],
            'primary_assignee_id' => $this->staff->id,
        ], $overrides);
    }

    /**
     * A General Memorandum task due three days ago, created by $creator and
     * assigned to $assignee (both default to Jamal, staff); the Memorandum
     * workflow makes Norhaya (supervisor) its reviewer.
     */
    private function generalTask(?User $creator = null, ?User $assignee = null): Task
    {
        $creator ??= $this->staff;
        $assignee ??= $creator;

        $this->actingAs($creator)->post(route('tasks.store'), $this->payload([
            'kind' => 'general',
            'pap_id' => null,
            'assigned_users' => [$assignee->id],
            'primary_assignee_id' => $assignee->id,
            'due_date' => now()->subDays(3)->toDateString(),
        ]))->assertSessionHasNoErrors();

        return Task::latest('id')->firstOrFail();
    }

    /* ------------------------------------------------------------------
     | Kind: General / PAP-based
     * ------------------------------------------------------------------ */

    /**
     * Tasks created without a kind (the fixtures) are PAP-based.
     */
    public function test_existing_tasks_are_pap_based(): void
    {
        $this->assertSame('pap', $this->overdueTask->fresh()->kind);
        $this->assertFalse($this->overdueTask->fresh()->isGeneral());
    }

    public function test_general_task_saves_without_pap_and_clears_pap_and_activity(): void
    {
        $activityId = $this->overdueTask->pap_activity_id;

        $response = $this->actingAs($this->staff)->post(route('tasks.store'), $this->payload([
            'kind' => 'general',
            // Sent by a stale form: ignored for a General task.
            'pap_id' => $this->papRod->id,
            'pap_activity_id' => $activityId,
        ]));

        $task = Task::latest('id')->firstOrFail();

        $response->assertSessionHasNoErrors()->assertRedirect(route('tasks.show', $task->id));
        $this->assertSame('general', $task->kind);
        $this->assertNull($task->pap_id);
        $this->assertNull($task->pap_activity_id);
        $this->assertTrue($task->isGeneral());
        $this->assertSame($this->supervisorReview->id, (int) $task->workflow_template_id);
        $this->assertSame([$this->supervisor->id], $task->reviews()->pluck('reviewer_id')->map(fn ($id) => (int) $id)->all());

        // Even an unknown PAP / activity id is simply ignored for a General task.
        $this->actingAs($this->staff)->post(route('tasks.store'), $this->payload([
            'kind' => 'general',
            'pap_id' => 999999,
            'pap_activity_id' => 999999,
        ]))->assertSessionHasNoErrors();

        $this->assertNull(Task::latest('id')->value('pap_id'));
    }

    public function test_pap_based_task_requires_a_pap(): void
    {
        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload(['pap_id' => null]))
            ->assertSessionHasErrors('pap_id');

        // Older forms send no kind: PAP-based, so the PAP is still required.
        $payload = $this->payload(['pap_id' => null]);
        unset($payload['kind']);

        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $payload)
            ->assertSessionHasErrors('pap_id');

        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload(['kind' => 'other']))
            ->assertSessionHasErrors('kind');

        $this->assertSame(3, Task::count());
    }

    public function test_pap_based_task_keeps_its_pap_and_activity(): void
    {
        $activityId = $this->overdueTask->pap_activity_id;

        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload(['pap_activity_id' => $activityId]))
            ->assertSessionHasNoErrors();

        $task = Task::latest('id')->firstOrFail();

        $this->assertSame('pap', $task->kind);
        $this->assertSame($this->papRod->id, (int) $task->pap_id);
        $this->assertSame($activityId, (int) $task->pap_activity_id);
    }

    public function test_activity_must_belong_to_the_pap(): void
    {
        $ldActivity = PapActivity::create([
            'pap_id' => $this->papLd->id,
            'title' => 'Legal consultation',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'status' => 'Ongoing',
        ]);

        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload(['pap_activity_id' => $ldActivity->id]))
            ->assertSessionHasErrors(['pap_activity_id' => 'The selected activity does not belong to the selected PAP.']);

        $this->assertSame(3, Task::count());
    }

    public function test_cannot_pick_a_pap_outside_the_users_scope(): void
    {
        // Omar (Staff, LD) only sees PAP-T-002, where he holds a task.
        $this->actingAs($this->legalStaff)
            ->get(route('tasks.create'))
            ->assertOk()
            ->assertViewHas('paps', fn ($paps) => $paps->pluck('id')->all() === [$this->papLd->id])
            ->assertDontSee('PAP-T-001');

        $this->actingAs($this->legalStaff)
            ->post(route('tasks.store'), $this->payload([
                'pap_id' => $this->papRod->id,
                'assigned_users' => [$this->legalStaff->id],
                'primary_assignee_id' => $this->legalStaff->id,
            ]))
            ->assertSessionHasErrors('pap_id');

        // A preselected PAP outside the scope is dropped.
        $this->actingAs($this->legalStaff)
            ->get(route('tasks.create', ['pap_id' => $this->papRod->id]))
            ->assertOk()
            ->assertViewHas('selectedPapId', null);

        // An unknown PAP id fails the same way.
        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload(['pap_id' => 999999]))
            ->assertSessionHasErrors('pap_id');

        $this->assertSame(3, Task::count());
    }

    public function test_user_without_visible_paps_starts_on_general(): void
    {
        $newcomer = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Nora Newcomer');

        $html = $this->actingAs($newcomer)
            ->get(route('tasks.create'))
            ->assertOk()
            ->assertViewHas('selectedKind', 'general')
            ->getContent();

        $this->assertMatchesRegularExpression('/<input type="radio" name="kind" value="general"\s+checked/', $html);
        $this->assertMatchesRegularExpression('/<input type="radio" name="kind" value="pap"\s+disabled/', $html);
        $this->assertStringContainsString('you cannot see any PAPs yet', $html);

        // And can still create a General task.
        $this->generalTask($newcomer);
        $this->assertSame((int) $newcomer->id, (int) Task::latest('id')->value('created_by'));
    }

    public function test_create_form_shows_kind_cards_and_accessible_fields(): void
    {
        $html = $this->actingAs($this->staff)->get(route('tasks.create'))->assertOk()->getContent();

        $this->assertStringContainsString('What kind of task?', $html);
        $this->assertStringContainsString('General task', $html);
        $this->assertStringContainsString('PAP-based task', $html);
        $this->assertStringContainsString('<legend class="visually-hidden">What kind of task?</legend>', $html);
        $this->assertStringContainsString('data-kind-section="pap"', $html);
        $this->assertStringContainsString('id="task-workflow-preview"', $html);
        $this->assertStringContainsString('aria-live="polite"', $html);
        $this->assertStringContainsString('id="taskFormData"', $html);
        $this->assertStringContainsString(asset('js/task-create.js'), $html);
        $this->assertStringContainsString(asset('css/task-flow.css'), $html);
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    /* ------------------------------------------------------------------
     | Task types and workflows
     * ------------------------------------------------------------------ */

    public function test_every_active_task_type_is_listed_with_its_workflow_preview(): void
    {
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);
        TaskType::create(['title' => 'Retired type', 'is_active' => false]);

        $response = $this->actingAs($this->staff)->get(route('tasks.create'))->assertOk();

        $response->assertViewHas('taskTypes', fn ($types) => $types->pluck('title')->all() === ['Concept Note', 'Memorandum'])
            ->assertViewHas('typeWorkflowIds', fn ($ids) => $ids[$this->memo->id] === $this->supervisorReview->id && $ids[$noWorkflow->id] === null)
            ->assertViewHas('workflowPreviews', function ($previews) {
                $steps = $previews[$this->supervisorReview->id]['steps'];

                return count($steps) === 1
                    && $steps[0]['name'] === 'Supervisor review stage'
                    && $steps[0]['reviewers'] === [['name' => 'Norhaya Ibrahim', 'kind' => 'Person']];
            })
            ->assertSee('Concept Note')
            ->assertDontSee('Retired type');

        // The embedded preview data holds reviewer names (as JSON).
        $this->assertStringContainsString('Norhaya Ibrahim', $response->getContent());
    }

    public function test_type_without_workflow_needs_a_chosen_workflow(): void
    {
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);

        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload(['task_type_id' => $noWorkflow->id]))
            ->assertSessionHasErrors(['workflow_template_id' => 'Concept Note has no review workflow yet. Choose one from the list.']);

        $inactive = $this->workflow('Old review', $this->divisionHead, active: false);

        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload(['task_type_id' => $noWorkflow->id, 'workflow_template_id' => $inactive->id]))
            ->assertSessionHasErrors('workflow_template_id');

        $this->assertSame(3, Task::count());

        // A chosen active workflow is used; the type stays untagged for staff.
        $divisionReview = $this->workflow('Division review', $this->divisionHead);

        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload([
                'task_type_id' => $noWorkflow->id,
                'workflow_template_id' => $divisionReview->id,
                'save_workflow_for_type' => 1,
            ]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Division review workflow') && ! str_contains($message, 'Future'));

        $task = Task::latest('id')->firstOrFail();
        $this->assertSame('Concept Note', $task->title);
        $this->assertSame($divisionReview->id, (int) $task->workflow_template_id);
        $this->assertSame([$this->divisionHead->id], $task->reviews()->pluck('reviewer_id')->map(fn ($id) => (int) $id)->all());
        $this->assertNull($noWorkflow->fresh()->workflow_template_id);
    }

    public function test_tagging_the_type_needs_permission_to_edit_task_types(): void
    {
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);
        $divisionReview = $this->workflow('Division review', $this->divisionHead);

        // A Division Head can create tasks but not edit task types.
        $this->actingAs($this->divisionHead)
            ->get(route('tasks.create'))
            ->assertViewHas('canTagTaskTypes', false)
            ->assertDontSee('name="save_workflow_for_type"', false);

        $this->actingAs($this->divisionHead)
            ->post(route('tasks.store'), $this->payload([
                'task_type_id' => $noWorkflow->id,
                'workflow_template_id' => $divisionReview->id,
                'save_workflow_for_type' => 1,
                'assigned_users' => [$this->divisionHead->id],
                'primary_assignee_id' => $this->divisionHead->id,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertNull($noWorkflow->fresh()->workflow_template_id);

        // An administrator may: the type now uses the workflow.
        $this->actingAs($this->admin)
            ->get(route('tasks.create'))
            ->assertViewHas('canTagTaskTypes', true)
            ->assertSee('name="save_workflow_for_type"', false);

        $this->actingAs($this->admin)
            ->post(route('tasks.store'), $this->payload([
                'task_type_id' => $noWorkflow->id,
                'workflow_template_id' => $divisionReview->id,
                'save_workflow_for_type' => 1,
            ]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'Future Concept Note tasks will use it too.'));

        $this->assertSame($divisionReview->id, (int) $noWorkflow->fresh()->workflow_template_id);

        // Without the box ticked nothing is tagged.
        $other = TaskType::create(['title' => 'Project Activity Report', 'is_active' => true]);

        $this->actingAs($this->admin)
            ->post(route('tasks.store'), $this->payload(['task_type_id' => $other->id, 'workflow_template_id' => $divisionReview->id]))
            ->assertSessionHasNoErrors();

        $this->assertNull($other->fresh()->workflow_template_id);
    }

    public function test_a_type_with_its_own_workflow_ignores_a_chosen_one(): void
    {
        $divisionReview = $this->workflow('Division review', $this->divisionHead);

        $this->actingAs($this->admin)
            ->post(route('tasks.store'), $this->payload([
                'workflow_template_id' => $divisionReview->id,
                'save_workflow_for_type' => 1,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame($this->supervisorReview->id, (int) Task::latest('id')->value('workflow_template_id'));
        $this->assertSame($this->supervisorReview->id, (int) $this->memo->fresh()->workflow_template_id);
    }

    public function test_custom_workflow_return_preselects_type_and_workflow(): void
    {
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);
        $divisionReview = $this->workflow('Division review', $this->divisionHead);
        $inactive = $this->workflow('Draft review', $this->divisionHead, active: false);

        $this->actingAs($this->admin)
            ->get(route('tasks.create', ['task_type_id' => $noWorkflow->id, 'workflow_template_id' => $divisionReview->id]))
            ->assertOk()
            ->assertViewHas('selectedTaskTypeId', $noWorkflow->id)
            ->assertViewHas('selectedWorkflowId', $divisionReview->id)
            ->assertViewHas('canBuildWorkflows', true)
            ->assertSee(e(route('workflow-templates.index', ['return' => 'task', 'for_type' => $noWorkflow->id])), false)
            ->assertSee('Create a custom workflow');

        // Only usable workflows can be preselected.
        $this->actingAs($this->admin)
            ->get(route('tasks.create', ['task_type_id' => $noWorkflow->id, 'workflow_template_id' => $inactive->id]))
            ->assertViewHas('selectedWorkflowId', null);

        // Staff cannot build workflows: no builder link.
        $this->actingAs($this->staff)
            ->get(route('tasks.create'))
            ->assertViewHas('canBuildWorkflows', false)
            ->assertDontSee('Create a custom workflow')
            ->assertSee('Ask an administrator to create one.');
    }

    /* ------------------------------------------------------------------
     | Preview endpoints
     * ------------------------------------------------------------------ */

    /**
     * Guests get 401 and a Reviewer-only account 403; inactive types are previewable only by task-type managers.
     */
    public function test_workflow_preview_endpoint_is_authorized(): void
    {
        $this->getJson(route('task-types.workflow-preview', $this->memo))->assertUnauthorized();

        $this->actingAs($this->reviewerOnly())
            ->getJson(route('task-types.workflow-preview', $this->memo))
            ->assertForbidden();

        $this->actingAs($this->staff)
            ->getJson(route('task-types.workflow-preview', $this->memo))
            ->assertOk()
            ->assertJsonPath('task_type.title', 'Memorandum')
            ->assertJsonPath('workflow.name', 'Supervisor review')
            ->assertJsonPath('workflow.steps.0.order', 1)
            ->assertJsonPath('workflow.steps.0.reviewers.0.name', 'Norhaya Ibrahim')
            ->assertJsonPath('workflow.steps.0.reviewers.0.kind', 'Person');

        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);

        $this->actingAs($this->staff)
            ->getJson(route('task-types.workflow-preview', $noWorkflow))
            ->assertOk()
            ->assertJsonPath('workflow', null);

        // Inactive types: only for people who manage task types.
        $retired = TaskType::create(['title' => 'Retired', 'is_active' => false, 'workflow_template_id' => $this->supervisorReview->id]);

        $this->actingAs($this->staff)->getJson(route('task-types.workflow-preview', $retired))->assertNotFound();
        $this->actingAs($this->admin)->getJson(route('task-types.workflow-preview', $retired))->assertOk();
    }

    /**
     * Inactive, stage-less and non-task workflows are left out.
     */
    public function test_workflow_options_endpoint_lists_usable_workflows_only(): void
    {
        $this->workflow('Draft review', $this->divisionHead, active: false);
        WorkflowTemplate::create(['name' => 'Empty review', 'process_type' => 'task', 'version' => 1, 'is_active' => true]);
        WorkflowTemplate::create(['name' => 'PAP approval', 'process_type' => 'pap', 'version' => 1, 'is_active' => true]);

        $this->actingAs($this->reviewerOnly())->getJson(route('tasks.workflow-options'))->assertForbidden();

        $names = collect($this->actingAs($this->staff)
            ->getJson(route('tasks.workflow-options'))
            ->assertOk()
            ->json('workflows'))->pluck('name')->all();

        $this->assertSame(['Supervisor review'], $names);
    }

    /* ------------------------------------------------------------------
     | Visibility of General tasks
     * ------------------------------------------------------------------ */

    public function test_general_tasks_are_visible_to_the_right_people_only(): void
    {
        // Created by Jamal (ROD), assigned to Omar (LD), reviewed by Norhaya.
        $task = $this->generalTask($this->staff, $this->legalStaff);

        $allowed = [
            'creator' => $this->staff,
            'assignee' => $this->legalStaff,
            'reviewer' => $this->supervisor,
            "creator's division head" => $this->divisionHead,
            'admin' => $this->admin,
        ];

        foreach ($allowed as $who => $user) {
            $this->actingAs($user)->get(route('tasks.show', $task))->assertOk();
            $this->assertContains($task->id, $this->actingAs($user)->get(route('tasks.index'))->viewData('tasks')->pluck('id')->all(), $who);
        }

        $outsider = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], $this->ids['unit'], 'Sitti Same Section');
        $otherSupervisor = $this->makeUser('Supervisor', $this->ids['ros'], $this->ids['rod'], $this->ids['unit'], 'Second Supervisor');

        $denied = [
            'other division head' => $this->otherDivisionHead,
            'sector head' => $this->sectorHead,
            'section supervisor (not reviewer)' => $otherSupervisor,
            'staff in the same section' => $outsider,
        ];

        foreach ($denied as $who => $user) {
            $this->actingAs($user)->get(route('tasks.show', $task))->assertForbidden();
            $this->assertNotContains($task->id, $this->actingAs($user)->get(route('tasks.index'))->viewData('tasks')->pluck('id')->all(), $who);
        }
    }

    public function test_a_division_head_sees_general_tasks_only_from_their_division(): void
    {
        $ldTask = $this->generalTask($this->legalStaff);

        $this->actingAs($this->otherDivisionHead)->get(route('tasks.show', $ldTask))->assertOk();
        $this->actingAs($this->divisionHead)->get(route('tasks.show', $ldTask))->assertForbidden();

        $search = $this->actingAs($this->divisionHead)->get(route('search.index', ['q' => $ldTask->title]))->assertOk();
        $this->assertStringNotContainsString(route('tasks.show', $ldTask), $search->getContent());
    }

    /* ------------------------------------------------------------------
     | Pages render with no PAP
     * ------------------------------------------------------------------ */

    /**
     * Task, list, My Work, dashboard, search, calendar, report and liaison pages all handle a task without a PAP.
     */
    public function test_pages_render_a_general_task_with_the_general_badge(): void
    {
        $task = $this->generalTask();
        $badge = 'class="tag tag--general"';

        $show = $this->actingAs($this->staff)->get(route('tasks.show', $task))->assertOk()->getContent();
        $this->assertStringContainsString($badge, $show);
        $this->assertStringContainsString('Not linked to a PAP or activity', $show);

        foreach ([
            route('tasks.index'),
            route('my-work.tasks', ['view' => 'all']),
        ] as $url) {
            $html = $this->actingAs($this->staff)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString($badge, $html, $url);
        }

        $this->actingAs($this->staff)->get(route('my-work.index'))->assertOk();
        $this->actingAs($this->supervisor)->get(route('my-work.reviews'))->assertOk();
        $this->actingAs($this->supervisor)->get(route('dashboard'))->assertOk();
        $this->actingAs($this->divisionHead)->get(route('dashboard'))->assertOk();
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($this->staff)->get(route('dashboard'))->assertOk();

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => $task->title]))
            ->assertOk()
            ->assertSee('General task');

        $events = collect($this->actingAs($this->staff)
            ->getJson(route('calendar.events', ['start' => now()->subDays(60)->toDateString(), 'end' => now()->addDays(60)->toDateString()]))
            ->assertOk()
            ->json())->firstWhere('id', 'task-'.$task->id);
        $this->assertSame('General', $events['extendedProps']['pap'] ?? null);

        $report = $this->actingAs($this->admin)->get(route('reports.generate', 'overdue-tasks'))->assertOk()->getContent();
        $this->assertStringContainsString($task->title, $report);
        $this->assertStringContainsString($badge, $report);

        $this->get(route('liaison.task.show', $task->qr_review_token))
            ->assertOk()
            ->assertSee('General task (not linked to a PAP)');
    }

    /**
     * The overdue report's division filter places a General task in its creator's division.
     */
    public function test_general_tasks_count_in_the_creators_division_report(): void
    {
        $task = $this->generalTask();

        $rows = $this->actingAs($this->admin)
            ->get(route('reports.generate', ['overdue-tasks', 'division_id' => $this->ids['rod']]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString($task->title, $rows);

        $rows = $this->actingAs($this->admin)
            ->get(route('reports.generate', ['overdue-tasks', 'division_id' => $this->ids['ld']]))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString($task->title, $rows);
    }

    public function test_general_tasks_report_by_the_creators_division_and_export_as_general(): void
    {
        $task = $this->generalTask();

        // Completion report by division: the General task counts in ROD (the
        // creator's division), and the row's drill-down list shows it.
        $filters = app(ReportService::class)->filters(request()->merge(['group_by' => 'division', 'division_id' => $this->ids['rod']]), $this->admin, 'task-completion');
        $report = app(ReportService::class)->taskCompletion($this->admin, $filters);
        $this->assertNull($report['rows']->firstWhere('group_id', null), 'No "No division" row');
        $rod = $report['rows']->firstWhere('group_id', $this->ids['rod']);
        $this->assertNotNull($rod);

        $listed = $this->actingAs($this->admin)->get(route('tasks.index', ['division' => $this->ids['rod']]))->viewData('tasks')->pluck('id')->all();
        $this->assertContains($task->id, $listed);
        $this->assertSame(Task::query()->whereIn('id', $listed)->count(), $rod['assigned']);

        $other = $this->actingAs($this->admin)->get(route('tasks.index', ['division' => $this->ids['ld']]))->viewData('tasks')->pluck('id')->all();
        $this->assertNotContains($task->id, $other);

        // Overdue report export: "General" in the PAP Code column.
        $body = $this->actingAs($this->admin)
            ->get(route('reports.generate', ['type' => 'overdue-tasks', 'export' => 'csv']))
            ->assertOk()
            ->streamedContent();
        $row = collect(preg_split('/\r?\n/', trim(substr($body, 3))))
            ->map(fn ($line) => str_getcsv($line, ',', '"', ''))
            ->first(fn ($cells) => ($cells[1] ?? null) === $task->title);
        $this->assertNotNull($row);
        $this->assertSame('General', $row[2]);
    }

    public function test_dashboards_count_general_tasks_only_for_people_who_can_open_them(): void
    {
        $task = $this->generalTask();
        $otherSupervisor = $this->makeUser('Supervisor', $this->ids['ros'], $this->ids['rod'], $this->ids['unit'], 'Second Supervisor');

        // A section Supervisor who is not on the task neither sees nor counts it.
        $view = $this->actingAs($otherSupervisor)->get(route('dashboard'))->assertOk();
        $this->assertNotContains($task->id, $view->viewData('overdueTasks')->pluck('id')->all());
        $this->assertNotContains($task->id, $view->viewData('sectionTasks')->pluck('task.id')->all());
        $this->assertStringNotContainsString(e($task->title), $view->getContent());

        // The creator's Division Head sees and counts it, with the General badge.
        $view = $this->actingAs($this->divisionHead)->get(route('dashboard'))->assertOk();
        $this->assertContains($task->id, $view->viewData('overdueTasks')->pluck('id')->all());
        $this->assertContains($task->id, $view->viewData('divisionTaskList')->pluck('id')->all());
        $this->assertStringContainsString('class="tag tag--general"', $view->getContent());

        // Another division's head does not.
        $view = $this->actingAs($this->otherDivisionHead)->get(route('dashboard'))->assertOk();
        $this->assertNotContains($task->id, $view->viewData('divisionTaskList')->pluck('id')->all());
    }

    /**
     * Types without a workflow are left out, except the task's own current type.
     */
    public function test_edit_dialog_offers_only_task_types_it_can_save(): void
    {
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);
        $task = $this->generalTask();

        $types = $this->actingAs($this->staff)->get(route('tasks.show', $task))->assertOk()->viewData('taskTypes');
        $this->assertContains($this->memo->id, $types->pluck('id')->all());
        $this->assertNotContains($noWorkflow->id, $types->pluck('id')->all());

        // A task whose own type has no workflow still lists it.
        $task->update(['task_type_id' => $noWorkflow->id]);
        $types = $this->actingAs($this->staff)->get(route('tasks.show', $task))->assertOk()->viewData('taskTypes');
        $this->assertContains($noWorkflow->id, $types->pluck('id')->all());
    }

    /* ------------------------------------------------------------------
     | Editing
     * ------------------------------------------------------------------ */

    public function test_creator_can_switch_a_task_between_general_and_pap_based(): void
    {
        $task = $this->generalTask();

        $html = $this->actingAs($this->staff)->get(route('tasks.show', $task))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<input type="radio" name="kind" value="general"\s+checked/', $html);

        $edit = [
            'task_type_id' => $this->memo->id,
            'priority' => 'High',
            'assigned_users' => [$this->staff->id],
            'primary_assignee_id' => $this->staff->id,
        ];

        // Keep it General: no PAP needed.
        $this->actingAs($this->staff)
            ->put(route('tasks.update', $task), $edit + ['kind' => 'general'])
            ->assertSessionHasNoErrors();
        $this->assertNull($task->fresh()->pap_id);
        $this->assertSame('High', $task->fresh()->priority);

        // Out-of-scope PAPs are refused.
        $this->actingAs($this->staff)
            ->put(route('tasks.update', $task), $edit + ['kind' => 'pap', 'pap_id' => $this->papLd->id])
            ->assertSessionHasErrors('pap_id');

        // To PAP-based.
        $this->actingAs($this->staff)
            ->put(route('tasks.update', $task), $edit + ['kind' => 'pap', 'pap_id' => $this->papRod->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('pap', $task->fresh()->kind);
        $this->assertSame($this->papRod->id, (int) $task->fresh()->pap_id);

        // Back to General clears the PAP.
        $this->actingAs($this->staff)
            ->put(route('tasks.update', $task), $edit + ['kind' => 'general', 'pap_id' => $this->papRod->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('general', $task->fresh()->kind);
        $this->assertNull($task->fresh()->pap_id);
    }

    public function test_editing_keeps_the_current_pap_and_a_chosen_workflow(): void
    {
        // A task whose type has no workflow keeps the one chosen at creation.
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);
        $divisionReview = $this->workflow('Division review', $this->divisionHead);

        $this->actingAs($this->staff)->post(route('tasks.store'), $this->payload([
            'task_type_id' => $noWorkflow->id,
            'workflow_template_id' => $divisionReview->id,
        ]))->assertSessionHasNoErrors();

        $task = Task::latest('id')->firstOrFail();

        // The PAP is later outside Jamal's scope: an edit that keeps it still saves.
        DB::table('task_assignments')->where('user_id', $this->staff->id)->whereNot('task_id', $task->id)->delete();
        DB::table('tasks')->where('assigned_to', $this->staff->id)->whereNot('id', $task->id)->update(['assigned_to' => $this->legalStaff->id, 'created_by' => $this->legalStaff->id]);

        $this->actingAs($this->staff)
            ->put(route('tasks.update', $task), [
                'kind' => 'pap',
                'pap_id' => $this->papRod->id,
                'task_type_id' => $noWorkflow->id,
                'priority' => 'Low',
                'assigned_users' => [$this->staff->id],
                'primary_assignee_id' => $this->staff->id,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('Low', $task->fresh()->priority);
        $this->assertSame($divisionReview->id, (int) $task->fresh()->workflow_template_id);
    }

    /* ------------------------------------------------------------------
     | Task types and workflow templates screens
     * ------------------------------------------------------------------ */

    public function test_task_types_screen_shows_the_linked_workflow_and_a_create_shortcut(): void
    {
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);

        $html = $this->actingAs($this->admin)->get(route('task-types.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Supervisor review', $html);
        $this->assertStringContainsString('Show the 1 step', $html);
        $this->assertStringContainsString('Supervisor review stage', $html);
        $this->assertStringContainsString('Norhaya Ibrahim (Person)', $html);
        $this->assertStringContainsString(e(route('workflow-templates.index', ['for_type' => $noWorkflow->id, 'link' => 1])), $html);
        $this->assertStringContainsString('Create workflow for this type', $html);

        // A task type can now be saved without a workflow.
        $this->actingAs($this->admin)
            ->post(route('task-types.store'), ['title' => 'Project Activity Report', '_dialog' => 'add-task-type'])
            ->assertSessionHasNoErrors();
        $this->assertNull(TaskType::where('title', 'Project Activity Report')->value('workflow_template_id'));
    }

    public function test_workflow_templates_screen_lists_the_task_types_using_each_template(): void
    {
        $html = $this->actingAs($this->admin)->get(route('workflow-templates.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Used by task types:', $html);
        $this->assertStringContainsString('>Memorandum</a>', $html);
    }

    public function test_create_workflow_for_a_type_links_it_only_from_the_task_types_shortcut(): void
    {
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);

        // The shortcut opens the Add dialog, ready for a Task workflow.
        $this->actingAs($this->admin)
            ->get(route('workflow-templates.index', ['for_type' => $noWorkflow->id, 'link' => 1]))
            ->assertOk()
            ->assertSee('Workflow for Concept Note')
            ->assertSee('value="Concept Note review"', false)
            ->assertSee('<input type="hidden" name="for_type" value="'.$noWorkflow->id.'">', false)
            ->assertSee('data-open-on-load', false);

        // From the task form (?return=task): created, not linked.
        $this->actingAs($this->admin)->post(route('workflow-templates.store'), [
            'name' => 'Concept note check',
            'process_type' => 'task',
            'for_type' => $noWorkflow->id,
            'return' => 'task',
        ])->assertRedirect();

        $this->assertNull($noWorkflow->fresh()->workflow_template_id);

        // From the shortcut: linked to the type.
        $response = $this->actingAs($this->admin)->post(route('workflow-templates.store'), [
            'name' => 'Concept note review',
            'process_type' => 'task',
            'for_type' => $noWorkflow->id,
            'link' => 1,
        ]);

        $template = WorkflowTemplate::where('name', 'Concept note review')->firstOrFail();
        $response->assertRedirect(route('workflow-templates.index', ['template' => $template->id, 'for_type' => $noWorkflow->id, 'link' => 1]).'#template-'.$template->id)
            ->assertSessionHas('success', 'Concept note review created and linked to Concept Note. Add its stages and reviewers, then activate it.');
        $this->assertSame($template->id, (int) $noWorkflow->fresh()->workflow_template_id);

        // Only a type without a workflow is linked.
        $this->actingAs($this->admin)->post(route('workflow-templates.store'), [
            'name' => 'Another memo review',
            'process_type' => 'task',
            'for_type' => $this->memo->id,
            'link' => 1,
        ]);
        $this->assertSame($this->supervisorReview->id, (int) $this->memo->fresh()->workflow_template_id);
    }

    /**
     * Opened from the task form, the workflow screen links back with the type and the new workflow preselected.
     */
    public function test_back_to_the_task_form_offers_the_new_active_workflow(): void
    {
        $noWorkflow = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);
        $divisionReview = $this->workflow('Division review', $this->divisionHead);

        $this->actingAs($this->admin)
            ->get(route('workflow-templates.index', ['for_type' => $noWorkflow->id, 'return' => 'task', 'template' => $divisionReview->id]))
            ->assertOk()
            ->assertSee('Refresh the list')
            ->assertSee(e(route('tasks.create', ['task_type_id' => $noWorkflow->id, 'workflow_template_id' => $divisionReview->id])), false);
    }

    /* ------------------------------------------------------------------
     | Assignees: active accounts only, picked by live search
     * ------------------------------------------------------------------ */

    public function test_create_form_people_pickers_search_active_accounts_as_you_type(): void
    {
        $inactive = User::factory()->create(['name' => 'Inactive Ismael', 'is_active' => false]);

        $html = $this->actingAs($this->staff)->get(route('tasks.create'))->assertOk()->getContent();

        $lookup = preg_quote(route('lookup.users'), '/');
        $this->assertMatchesRegularExpression('/<select name="assigned_users\[\]" id="assigned_users"[^>]*data-remote="'.$lookup.'"/', $html);
        $this->assertMatchesRegularExpression('/<select name="primary_assignee_id" id="primary_assignee_id"[^>]*data-remote="'.$lookup.'"/', $html);
        // The full list is no longer sent with the page.
        $this->assertStringNotContainsString('Inactive Ismael', $html);
        $this->assertStringNotContainsString('>Omar Legal</option>', $html);

        // After a failed save the people already chosen are kept.
        $this->actingAs($this->staff)
            ->withSession(['_old_input' => ['assigned_users' => [(string) $this->legalStaff->id], 'primary_assignee_id' => (string) $this->legalStaff->id]])
            ->get(route('tasks.create'))
            ->assertOk()
            ->assertSee('<option value="'.$this->legalStaff->id.'" selected>Omar Legal</option>', false);

        $this->assertFalse($inactive->fresh()->is_active);
    }

    public function test_a_deactivated_account_cannot_be_assigned(): void
    {
        $inactive = User::factory()->create(['name' => 'Inactive Ismael', 'is_active' => false]);

        $before = Task::count();

        $this->actingAs($this->staff)
            ->post(route('tasks.store'), $this->payload([
                'assigned_users' => [$this->staff->id, $inactive->id],
            ]))
            ->assertSessionHasErrors('assigned_users.1');

        $this->assertSame($before, Task::count());
    }

    public function test_editing_keeps_an_assignee_whose_account_was_deactivated_but_adds_no_new_ones(): void
    {
        $task = $this->generalTask();
        $this->staff->forceFill(['is_active' => false])->save();
        $inactive = User::factory()->create(['is_active' => false]);

        $edit = [
            'kind' => 'general',
            'task_type_id' => $this->memo->id,
            'priority' => 'High',
            'primary_assignee_id' => $this->staff->id,
        ];

        // Already on the task: other edits still save.
        $this->actingAs($this->staff)
            ->put(route('tasks.update', $task), $edit + ['assigned_users' => [$this->staff->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('High', $task->fresh()->priority);

        // Not on the task and inactive: refused.
        $this->actingAs($this->staff)
            ->put(route('tasks.update', $task), $edit + ['assigned_users' => [$this->staff->id, $inactive->id]])
            ->assertSessionHasErrors('assigned_users.1');
    }

    /* ------------------------------------------------------------------
     | All tasks: General tasks only
     * ------------------------------------------------------------------ */

    public function test_all_tasks_can_list_general_tasks_only(): void
    {
        $general = $this->generalTask();

        $html = $this->actingAs($this->admin)
            ->get(route('tasks.index', ['pap' => 'general']))
            ->assertOk()
            ->assertSee($general->title)
            ->assertDontSee($this->overdueTask->title)
            ->assertSee('General tasks (no PAP)')
            ->getContent();

        $this->assertMatchesRegularExpression('/<option value="general" selected>General tasks \(no PAP\)<\/option>/', $html);

        // A PAP still filters by that PAP.
        $this->actingAs($this->admin)
            ->get(route('tasks.index', ['pap' => $this->papRod->id]))
            ->assertOk()
            ->assertSee($this->overdueTask->title)
            ->assertDontSee($general->title);
    }
}
