<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Task;
use App\Models\TaskReview;
use App\Models\User;

/**
 * Track C2: the task list only shows tasks the viewer can open
 * (WorkflowProgressService::openableTasks), so no row links to a 403.
 *
 * Fixtures (ReportTestCase): ROD tasks of Staff Jamal Usman (Assessment
 * Section), one LD task of Omar Legal. Added here: a ROD task of a staff
 * member outside the Assessment Section, and an LD task Jamal reviews.
 */
class TaskListScopingTest extends ReportTestCase
{
    private Task $rodOtherSectionTask;

    private Task $ldTask;

    private Task $ldReviewedByJamal;

    /**
     * Adds a ROD task held by a staff member outside the Assessment Section and
     * an LD task (For Review) with a Pending review assigned to Jamal.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $rodClerk = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Rohaina Pangandaman');
        $this->rodOtherSectionTask = $this->makeTask($this->papRod, $rodClerk, 'In Progress', now()->addDays(6));

        $this->ldTask = Task::where('pap_id', $this->papLd->id)->firstOrFail();

        $this->ldReviewedByJamal = $this->makeTask($this->papLd, $this->legalStaff, 'For Review', now()->addDays(3));
        TaskReview::create([
            'task_id' => $this->ldReviewedByJamal->id,
            'reviewer_id' => $this->staff->id,
            'review_order' => 1,
            'status' => 'Pending',
        ]);
    }

    /**
     * Ids of the tasks on the All tasks list for $user, sorted.
     *
     * @return array<int>
     */
    private function listedIds(User $user): array
    {
        return $this->actingAs($user)
            ->get(route('tasks.index'))
            ->assertOk()
            ->viewData('tasks')
            ->pluck('id')
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Asserts $user can open (200) every task listed for them.
     */
    private function assertEveryRowOpens(User $user): void
    {
        foreach ($this->listedIds($user) as $taskId) {
            $this->actingAs($user)
                ->get(route('tasks.show', $taskId))
                ->assertOk();
        }
    }

    /**
     * Jamal sees his own tasks and the LD task he reviews, nothing else.
     */
    public function test_staff_sees_only_own_assigned_and_reviewed_tasks(): void
    {
        $ids = $this->listedIds($this->staff);

        $this->assertContains($this->overdueTask->id, $ids);
        $this->assertContains($this->completedTask->id, $ids);
        $this->assertContains($this->ldReviewedByJamal->id, $ids);
        $this->assertNotContains($this->rodOtherSectionTask->id, $ids);
        $this->assertNotContains($this->ldTask->id, $ids);

        $this->assertEveryRowOpens($this->staff);
    }

    public function test_staff_cannot_open_the_rows_they_no_longer_see(): void
    {
        $this->actingAs($this->staff)
            ->get(route('tasks.show', $this->rodOtherSectionTask))
            ->assertForbidden();
    }

    public function test_reviewer_role_sees_only_tasks_they_review(): void
    {
        $reviewer = User::factory()->create(['name' => 'Datu Omar Sinsuat']);
        $reviewer->roles()->attach(Role::where('name', 'Reviewer')->value('id'));

        TaskReview::create([
            'task_id' => $this->ldTask->id,
            'reviewer_id' => $reviewer->id,
            'review_order' => 1,
            'status' => 'Pending',
        ]);

        $this->assertSame([$this->ldTask->id], $this->listedIds($reviewer->fresh()));
        $this->assertEveryRowOpens($reviewer->fresh());
    }

    public function test_supervisor_sees_section_tasks_only(): void
    {
        $ids = $this->listedIds($this->supervisor);

        $this->assertContains($this->overdueTask->id, $ids);
        $this->assertNotContains($this->rodOtherSectionTask->id, $ids);
        $this->assertNotContains($this->ldTask->id, $ids);

        $this->assertEveryRowOpens($this->supervisor);
    }

    public function test_division_and_sector_heads_see_their_area(): void
    {
        foreach ([$this->divisionHead, $this->sectorHead] as $head) {
            $ids = $this->listedIds($head);

            $this->assertContains($this->overdueTask->id, $ids);
            $this->assertContains($this->rodOtherSectionTask->id, $ids);
            $this->assertNotContains($this->ldTask->id, $ids);

            $this->assertEveryRowOpens($head);
        }

        $this->assertContains($this->ldTask->id, $this->listedIds($this->otherDivisionHead));
        $this->assertNotContains($this->overdueTask->id, $this->listedIds($this->otherDivisionHead));
    }

    public function test_admin_sees_every_task(): void
    {
        $this->assertSame(
            Task::orderBy('id')->pluck('id')->all(),
            $this->listedIds($this->admin)
        );
    }

    /**
     * Filtering or searching by an out-of-scope task's id never reveals it.
     */
    public function test_status_filter_and_search_stay_within_scope(): void
    {
        $this->actingAs($this->staff)
            ->get(route('tasks.index', ['status' => 'In Progress']))
            ->assertOk()
            ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->all() === [$this->overdueTask->id]);

        $this->actingAs($this->staff)
            ->get(route('tasks.index', ['search' => (string) $this->ldTask->id]))
            ->assertOk()
            ->assertViewHas('tasks', fn ($tasks) => !$tasks->pluck('id')->contains($this->ldTask->id));
    }

    /**
     * The TSK-YYYY-NNNN control number (any case) and #id both find the task.
     */
    public function test_search_accepts_the_printed_task_number(): void
    {
        $task = $this->overdueTask->fresh();
        $printed = $task->controlNumber();

        $this->assertMatchesRegularExpression('/^TSK-\d{4}-\d{4,}$/', $printed);

        foreach ([$printed, strtolower($printed), '#' . $task->id] as $term) {
            $this->actingAs($this->staff)
                ->get(route('tasks.index', ['search' => $term]))
                ->assertOk()
                ->assertViewHas('tasks', fn ($tasks) => $tasks->pluck('id')->contains($task->id))
                ->assertSee($printed);
        }

        // Out-of-scope tasks stay hidden even when searched by number.
        $this->actingAs($this->staff)
            ->get(route('tasks.index', ['search' => $this->ldTask->controlNumber()]))
            ->assertOk()
            ->assertViewHas('tasks', fn ($tasks) => !$tasks->pluck('id')->contains($this->ldTask->id));
    }

    public function test_list_header_shows_count_once_and_no_inline_styles(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('Tasks you can open')
            ->assertDontSee('Task List')
            ->assertDontSee('Task records and their current status.')
            ->getContent();

        $this->assertStringNotContainsString('.task-confirm-hint {', $html);

        $this->actingAs($this->admin)
            ->get(route('tasks.index', ['show' => 'deleted']))
            ->assertOk()
            ->assertSee('0 deleted');
    }
}
