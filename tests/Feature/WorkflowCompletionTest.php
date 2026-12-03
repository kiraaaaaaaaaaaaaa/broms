<?php

namespace Tests\Feature;

use App\Models\PapActivity;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskReview;
use App\Models\TaskRouting;
use App\Models\User;
use App\Services\WorkflowProgressService;
use Illuminate\Support\Facades\DB;

/**
 * Track C2: one workflow engine (WorkflowProgressService) for the active
 * group, completion and progress.
 *
 * Covers the "any"/"all" completion rules, required vs optional routings,
 * the reviewer action and admin status-override endpoints, forwarding the
 * next review group via submit-for-review, and the single progress figure
 * shown on the task page, task list and PAP activity.
 *
 * Fixtures: each test builds an RPT assessment roll task on PAP-T-001 (ROD),
 * assigned to Jamal Usman and normally already submitted (For Review), via
 * submittedTask(); forward() then marks a review group as forwarded. Relies on
 * ReportTestCase for the staff, admin, PAP, ODG office id, the "Tax Caravan
 * Cotabato" activity and its completed task.
 */
class WorkflowCompletionTest extends ReportTestCase
{
    private int $templateId;

    private int $stepNo = 0;

    /**
     * Load the ReportTestCase fixtures and create the active task workflow
     * template every step in the test is attached to.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->templateId = DB::table('workflow_templates')->insertGetId([
            'name' => 'RPT assessment roll review',
            'process_type' => 'task',
            'version' => 1,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Append a review step to the template with the given completion rule
     * ('all' or 'any') and required flag; step_order increments per call.
     *
     * @return int The new workflow_steps id.
     */
    private function step(string $rule = 'all', bool $required = true): int
    {
        $this->stepNo++;

        return DB::table('workflow_steps')->insertGetId([
            'workflow_template_id' => $this->templateId,
            'step_order' => $this->stepNo,
            'step_name' => 'Step '.$this->stepNo,
            'action_type' => 'review',
            'completion_rule' => $rule,
            'is_required' => $required,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Create a user with the Reviewer role.
     */
    private function reviewer(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->roles()->attach(Role::where('name', 'Reviewer')->value('id'));

        return $user->fresh();
    }

    /**
     * Create the RPT assessment roll task on the ROD PAP in the given status,
     * linked to the test template, with the staff user as Primary assignee.
     */
    private function submittedTask(string $status = 'For Review'): Task
    {
        $task = Task::create([
            'pap_id' => $this->papRod->id,
            'title' => 'Validate RPT assessment roll, Cotabato City',
            'assigned_to' => $this->staff->id,
            'created_by' => $this->staff->id,
            'status_id' => DB::table('task_statuses')->where('name', $status)->value('id'),
            'priority' => 'High',
            'due_date' => now()->addDays(4)->toDateString(),
            'qr_review_token' => bin2hex(random_bytes(16)),
            'workflow_template_id' => $this->templateId,
        ]);

        DB::table('task_assignments')->insert([
            'task_id' => $task->id,
            'user_id' => $this->staff->id,
            'assignment_role' => 'Primary',
        ]);

        return $task;
    }

    /**
     * Add an internal reviewer to the task for a step; $order is the review
     * group (review_order) the review belongs to.
     */
    private function review(Task $task, User $reviewer, int $stepId, int $order, string $status = 'Pending'): TaskReview
    {
        return TaskReview::create([
            'task_id' => $task->id,
            'reviewer_id' => $reviewer->id,
            'workflow_step_id' => $stepId,
            'review_order' => $order,
            'status' => $status,
        ]);
    }

    /**
     * Add an external routing of the task to the ODG office for a step and
     * review group. Pending routings get no dispatched_at.
     */
    private function routing(Task $task, int $stepId, int $order, string $status = 'Dispatched'): TaskRouting
    {
        return TaskRouting::create([
            'task_id' => $task->id,
            'workflow_step_id' => $stepId,
            'destination_type' => 'office',
            'destination_id' => $this->ids['odg'],
            'review_order' => $order,
            'status' => $status,
            'qr_token' => bin2hex(random_bytes(16)),
            'dispatched_at' => $status === 'Pending' ? null : now(),
        ]);
    }

    /**
     * Write the activity-log entries that mark review group $order as
     * forwarded, plus a single "Submitted for Review" entry if none exists yet.
     */
    private function forward(Task $task, int $order): void
    {
        TaskActivityLog::create([
            'task_id' => $task->id,
            'user_id' => $this->staff->id,
            'action' => 'Workflow Group Forwarded',
            'details' => ['review_order' => $order],
        ]);

        TaskActivityLog::firstOrCreate(
            ['task_id' => $task->id, 'action' => 'Submitted for Review'],
            ['user_id' => $this->staff->id, 'details' => []]
        );
    }

    /**
     * Submit the reviewer's own action on a review (tasks.reviews.reviewer-action)
     * from the task page, and return the test response.
     */
    private function act(User $reviewer, Task $task, TaskReview $review, string $status = 'Completed')
    {
        return $this->actingAs($reviewer)
            ->from(route('tasks.show', $task))
            ->put(route('tasks.reviews.reviewer-action', [$task, $review]), [
                'status' => $status,
                'remarks' => 'Checked against the 2026 schedule of market values.',
            ]);
    }

    /**
     * The task's current status name, re-read from the database.
     */
    private function statusOf(Task $task): ?string
    {
        return $task->fresh('status')->status?->name;
    }

    /* ------------------------------------------------------------------
     | Completion rules
     * ------------------------------------------------------------------ */

    // In an "any" group, the first reviewer to complete closes the group: the other
    // reviews become Not Applicable, the next group becomes active, and the task
    // completes only when that ("all") group is done too.
    public function test_any_rule_marks_siblings_not_applicable_and_advances_to_next_group(): void
    {
        $task = $this->submittedTask();
        $anyStep = $this->step('any');
        $allStep = $this->step('all');

        $a = $this->reviewer('Bai Sittie Ampatuan');
        $b = $this->reviewer('Datu Omar Sinsuat');
        $c = $this->reviewer('Norhana Kusain');
        $d = $this->reviewer('Abdulrahman Mangudadatu');

        // Group 1 ("any"): A, B (already Received) and C. Group 2 ("all"): D.
        $reviewA = $this->review($task, $a, $anyStep, 1);
        $reviewB = $this->review($task, $b, $anyStep, 1, 'Received');
        $reviewC = $this->review($task, $c, $anyStep, 1);
        $reviewD = $this->review($task, $d, $allStep, 2);
        $this->forward($task, 1);

        $this->act($a, $task, $reviewA)
            ->assertRedirect(route('tasks.show', $task))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'needs only one approval'));

        $this->assertSame('Completed', $reviewA->fresh()->status);
        $this->assertSame('Not Applicable', $reviewB->fresh()->status);
        $this->assertSame('Not Applicable', $reviewC->fresh()->status);
        $this->assertSame('Pending', $reviewD->fresh()->status);
        $this->assertDatabaseHas('task_activity_logs', ['task_id' => $task->id, 'action' => 'Reviews Marked Not Applicable']);

        // Group 2 is now active; the task waits for it.
        $workflow = app(WorkflowProgressService::class);
        $fresh = $task->fresh(WorkflowProgressService::WORKFLOW_RELATIONS);
        $this->assertSame(2, $workflow->activeGroup($fresh));
        $this->assertSame('For Review', $this->statusOf($task));

        // B no longer has the task in My Work > Waiting for my review.
        $this->actingAs($b)->get(route('my-work.reviews'))
            ->assertOk()
            ->assertViewHas('tasks', fn ($tasks) => $tasks->isEmpty());

        $this->forward($task, 2);
        $this->act($d, $task, $reviewD)
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'task is now Completed'));

        $this->assertSame('Completed', $this->statusOf($task));
        $this->assertNotNull($task->fresh()->completed_at);
        $this->assertDatabaseHas('task_activity_logs', ['task_id' => $task->id, 'action' => 'Task Completed']);
    }

    // With only one "any" group, one reviewer's completion marks the other review
    // Not Applicable and completes the task straight away.
    public function test_any_rule_single_group_completes_the_task_on_first_completion(): void
    {
        $task = $this->submittedTask();
        $anyStep = $this->step('any');
        $a = $this->reviewer('Bai Sittie Ampatuan');
        $b = $this->reviewer('Datu Omar Sinsuat');
        $reviewA = $this->review($task, $a, $anyStep, 1);
        $reviewB = $this->review($task, $b, $anyStep, 1);
        $this->forward($task, 1);

        $this->act($b, $task, $reviewB);

        $this->assertSame('Not Applicable', $reviewA->fresh()->status);
        $this->assertSame('Completed', $this->statusOf($task));
    }

    // A Returned review in an "any" group blocks the group and the task from
    // completing, even when a sibling review is Completed.
    public function test_any_rule_does_not_complete_while_returned(): void
    {
        $task = $this->submittedTask();
        $anyStep = $this->step('any');
        $a = $this->reviewer('Bai Sittie Ampatuan');
        $b = $this->reviewer('Datu Omar Sinsuat');
        $reviewA = $this->review($task, $a, $anyStep, 1);
        $reviewB = $this->review($task, $b, $anyStep, 1);
        $this->forward($task, 1);

        // B returns the document: the task goes For Revision.
        $this->act($b, $task, $reviewB, 'Returned');
        $this->assertSame('Returned', $reviewB->fresh()->status);
        $this->assertSame('For Revision', $this->statusOf($task));

        // A's approval is refused until the assignee resubmits.
        $this->act($a, $task, $reviewA)
            ->assertSessionHas('error', 'The document was returned for revision; wait for the resubmission.');
        $this->assertSame('Pending', $reviewA->fresh()->status);
        $this->assertSame('For Revision', $this->statusOf($task));

        // Even with a Completed sibling (e.g. an admin override), a Returned
        // review keeps the "any" group open and evaluateCompletion stays put.
        $reviewA->update(['status' => 'Completed', 'reviewed_at' => now()]);
        $workflow = app(WorkflowProgressService::class);
        $loaded = $task->fresh(WorkflowProgressService::WORKFLOW_RELATIONS);
        $this->assertFalse($workflow->isGroupSatisfied($loaded, 1));
        $this->assertSame(['not_applicable' => 0, 'completed' => false], $workflow->evaluateCompletion($task->fresh()));
        $this->assertSame('For Revision', $this->statusOf($task));
        $this->assertSame('Returned', $reviewB->fresh()->status);

        // The same state on a task wrongly left For Review still does not complete.
        $task->fresh()->update(['status_id' => DB::table('task_statuses')->where('name', 'For Review')->value('id')]);
        $this->assertFalse($workflow->evaluateCompletion($task->fresh())['completed']);
        $this->assertSame('For Review', $this->statusOf($task));
    }

    // tasks.reviews.update-status is the admin override: reviewers get 403 even on their own review.
    public function test_reviewer_cannot_use_the_admin_status_override(): void
    {
        $task = $this->submittedTask();
        $anyStep = $this->step('any');
        $a = $this->reviewer('Bai Sittie Ampatuan');
        $b = $this->reviewer('Datu Omar Sinsuat');
        $reviewA = $this->review($task, $a, $anyStep, 1);
        $reviewB = $this->review($task, $b, $anyStep, 1, 'Not Applicable');
        // Group 1 is deliberately not forwarded.

        $this->actingAs($a)
            ->put(route('tasks.reviews.update-status', [$task, $reviewA]), [
                'status' => 'Completed',
                'remarks' => 'Skipping ahead.',
            ])
            ->assertForbidden();

        $this->actingAs($b)
            ->put(route('tasks.reviews.update-status', [$task, $reviewB]), [
                'status' => 'Pending',
                'remarks' => 'Reopening my review.',
            ])
            ->assertForbidden();

        $this->assertSame('Pending', $reviewA->fresh()->status);
        $this->assertSame('Not Applicable', $reviewB->fresh()->status);
        $this->assertSame('For Review', $this->statusOf($task));

        // An administrator can still override.
        $this->actingAs($this->admin)
            ->from(route('tasks.show', $task))
            ->put(route('tasks.reviews.update-status', [$task, $reviewA]), [
                'status' => 'Received',
                'remarks' => 'Logged on behalf of the reviewer.',
            ])
            ->assertRedirect(route('tasks.show', $task));

        $this->assertSame('Received', $reviewA->fresh()->status);
    }

    // In an "all" group, one completion leaves the other review Pending and the task
    // For Review; the task completes after the last reviewer completes.
    public function test_all_rule_waits_for_every_reviewer(): void
    {
        $task = $this->submittedTask();
        $allStep = $this->step('all');
        $a = $this->reviewer('Bai Sittie Ampatuan');
        $b = $this->reviewer('Datu Omar Sinsuat');
        $reviewA = $this->review($task, $a, $allStep, 1);
        $reviewB = $this->review($task, $b, $allStep, 1);
        $this->forward($task, 1);

        $this->act($a, $task, $reviewA);

        $this->assertSame('Pending', $reviewB->fresh()->status);
        $this->assertSame('For Review', $this->statusOf($task));

        $this->act($b, $task, $reviewB);

        $this->assertSame('Completed', $this->statusOf($task));
    }

    // A required external routing in the same group keeps the task For Review after the
    // internal review completes; the task completes once the liaison marks the routing
    // Completed through the QR liaison page (liaison.routing.update).
    public function test_required_routing_blocks_completion_until_the_liaison_completes_it(): void
    {
        $task = $this->submittedTask();
        $step = $this->step('any');
        $a = $this->reviewer('Bai Sittie Ampatuan');
        $reviewA = $this->review($task, $a, $step, 1);
        $routing = $this->routing($task, $step, 1, 'Dispatched');
        $this->forward($task, 1);

        $this->act($a, $task, $reviewA);

        // Internal "any" rule is met, but the required routing is not.
        $this->assertSame('For Review', $this->statusOf($task));
        $this->assertSame(1, app(WorkflowProgressService::class)
            ->activeGroup($task->fresh(WorkflowProgressService::WORKFLOW_RELATIONS)));

        $this->actingAs($this->staff)
            ->post(route('liaison.routing.update', [$task->qr_review_token, $routing->id]), [
                'status' => 'Completed',
                'receiving_name' => 'Hadji Ali Pendatun',
                'remarks' => 'Received by the records section, ODG.',
            ])
            ->assertRedirect(route('liaison.task.show', $task->qr_review_token));

        $this->assertSame('Completed', $routing->fresh()->status);
        $this->assertSame('Completed', $this->statusOf($task));
    }

    // A still-Dispatched routing on a non-required step does not stop the task from
    // completing when the group's review completes.
    public function test_optional_routing_does_not_block_completion(): void
    {
        $task = $this->submittedTask();
        $step = $this->step('all');
        $optionalStep = $this->step('all', required: false);
        $a = $this->reviewer('Bai Sittie Ampatuan');
        $reviewA = $this->review($task, $a, $step, 1);
        $this->routing($task, $optionalStep, 1, 'Dispatched');
        $this->forward($task, 1);

        $this->act($a, $task, $reviewA);

        $this->assertSame('Completed', $this->statusOf($task));
    }

    // A second submit-for-review call (not resubmit-for-review), made once group 1's
    // "any" step is satisfied (one Completed, one Pending), forwards group 2.
    public function test_submit_for_review_forwards_the_group_after_an_any_step(): void
    {
        $task = $this->submittedTask();
        $anyStep = $this->step('any');
        $allStep = $this->step('all');
        // Group 1 has one Completed and one Pending review; group 2 waits.
        $this->review($task, $this->reviewer('Bai Sittie Ampatuan'), $anyStep, 1, 'Completed');
        $this->review($task, $this->reviewer('Datu Omar Sinsuat'), $anyStep, 1, 'Pending');
        $this->review($task, $this->reviewer('Norhana Kusain'), $allStep, 2);
        $this->forward($task, 1);

        $this->actingAs($this->staff)
            ->from(route('tasks.show', $task))
            ->post(route('tasks.submit-for-review', $task), ['remarks' => 'Forwarding to the assessment chief.'])
            ->assertSessionHas('success');

        $this->assertTrue(
            TaskActivityLog::where('task_id', $task->id)
                ->where('action', 'Workflow Group Forwarded')
                ->get()
                ->contains(fn ($log) => (int) data_get($log->details, 'review_order') === 2)
        );
    }

    /* ------------------------------------------------------------------
     | Progress: one number on every screen
     * ------------------------------------------------------------------ */

    // WorkflowProgressService's figure (63%, 1 of 2 groups) matches Task::progress, the
    // task page, the task list and the PAP activity average.
    public function test_progress_is_the_same_on_task_list_task_page_service_and_activity(): void
    {
        $activity = PapActivity::where('title', 'Tax Caravan Cotabato')->firstOrFail();

        $task = $this->submittedTask();
        $task->update(['pap_activity_id' => $activity->id]);
        // Group 1 ("all"): both reviews Completed. Group 2 ("any"): one
        // Received, one Pending, plus a required routing still Dispatched.
        $s1 = $this->step('all');
        $s2 = $this->step('any');
        $this->review($task, $this->reviewer('Bai Sittie Ampatuan'), $s1, 1, 'Completed');
        $this->review($task, $this->reviewer('Datu Omar Sinsuat'), $s1, 1, 'Completed');
        $this->review($task, $this->reviewer('Norhana Kusain'), $s2, 2, 'Received');
        $this->review($task, $this->reviewer('Abdulrahman Mangudadatu'), $s2, 2, 'Pending');
        $this->routing($task, $s2, 2, 'Dispatched');
        $this->forward($task, 1);
        $this->forward($task, 2);

        $workflow = app(WorkflowProgressService::class);
        $loaded = $task->fresh(WorkflowProgressService::WORKFLOW_RELATIONS);

        // Group 1 done (100). Group 2: reviews "any" -> best is Received (50),
        // required routing Dispatched (0) -> 25. Average of groups = 62.5 -> 63.
        $detail = $workflow->progressDetail($loaded);
        $this->assertSame(['percent' => 63, 'groups_done' => 1, 'groups_total' => 2], $detail);
        $this->assertSame(63.0, $loaded->progress);

        $this->actingAs($this->staff)
            ->get(route('tasks.show', $task))
            ->assertOk()
            ->assertViewHas('workflowProgress', $detail)
            ->assertSee('1 of 2 workflow steps done');

        $this->actingAs($this->admin)
            ->get(route('tasks.index', ['search' => 'Validate RPT']))
            ->assertOk()
            ->assertSeeInOrder(['Validate RPT assessment roll', '63%', '1/2 steps']);

        // Activity progress averages its countable tasks with the same rule:
        // the fixture's Completed task (100), the In Progress task with no
        // steps (0) and this one (63).
        $expected = round((100 + 0 + 63) / 3, 2);
        $this->assertSame($expected, PapActivity::with('tasks')->find($activity->id)->progress);

        // A Completed task always reads 100.
        $this->assertSame(100, $workflow->progress($this->completedTask->fresh(WorkflowProgressService::PROGRESS_RELATIONS)));
    }
}
