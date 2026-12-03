<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskReview;
use App\Models\TaskRouting;
use App\Models\User;

/**
 * Track C: soft delete follows the tasks.delete permission and PAP scope.
 * Fixtures (ReportTestCase, seeded RoleSeeder matrix): overdueTask sits on
 * PAP-T-001 in ROD (ROS sector), created by Staff Jamal Usman.
 */
class TaskDeleteScopeTest extends ReportTestCase
{
    public function test_division_head_can_delete_a_task_in_own_division(): void
    {
        $this->actingAs($this->divisionHead)
            ->delete(route('tasks.destroy', $this->overdueTask))
            ->assertRedirect(route('tasks.index'));

        $this->assertSoftDeleted('tasks', ['id' => $this->overdueTask->id]);
    }

    public function test_sector_head_can_delete_a_task_in_own_sector(): void
    {
        $this->actingAs($this->sectorHead)
            ->delete(route('tasks.destroy', $this->overdueTask))
            ->assertRedirect(route('tasks.index'));

        $this->assertSoftDeleted('tasks', ['id' => $this->overdueTask->id]);
    }

    public function test_division_head_of_another_division_gets_403(): void
    {
        $this->actingAs($this->otherDivisionHead)
            ->delete(route('tasks.destroy', $this->overdueTask))
            ->assertForbidden();

        $this->assertNotSoftDeleted('tasks', ['id' => $this->overdueTask->id]);
    }

    public function test_staff_creator_and_supervisor_lack_tasks_delete(): void
    {
        // Jamal (Staff) created the task; Staff is not seeded with tasks.delete.
        $this->actingAs($this->staff)
            ->delete(route('tasks.destroy', $this->overdueTask))
            ->assertForbidden();

        $this->actingAs($this->supervisor)
            ->delete(route('tasks.destroy', $this->overdueTask))
            ->assertForbidden();

        $this->assertNotSoftDeleted('tasks', ['id' => $this->overdueTask->id]);
    }

    /* ------------------------------------------------------------------
     | Delete rights matrix (lead decision, round 4): a creator without
     | tasks.delete may delete their own task only while it is Pending and
     | no review or routing has moved past Pending.
     * ------------------------------------------------------------------ */

    /**
     * A Pending PAP-T-001 task created by and assigned to $creator, with one
     * Pending review by the supervisor (nothing has started yet).
     */
    private function pendingTaskOf(User $creator): Task
    {
        $task = $this->makeTask($this->papRod, $creator, 'Pending', now()->addDays(7));

        TaskReview::create([
            'task_id' => $task->id,
            'reviewer_id' => $this->supervisor->id,
            'review_order' => 1,
            'status' => 'Pending',
        ]);

        return $task;
    }

    /**
     * Whether the task list shown to $user includes a delete form for $task.
     */
    private function deleteButtonShown(User $user, Task $task): bool
    {
        $html = $this->actingAs($user)->get(route('tasks.index'))->assertOk()->getContent();

        return str_contains($html, 'action="'.route('tasks.destroy', $task).'"');
    }

    public function test_staff_creator_can_delete_own_task_that_has_not_started(): void
    {
        $task = $this->pendingTaskOf($this->staff);

        $this->assertTrue($this->deleteButtonShown($this->staff, $task));

        $this->actingAs($this->staff)
            ->delete(route('tasks.destroy', $task))
            ->assertRedirect(route('tasks.index'));

        $this->assertSoftDeleted('tasks', ['id' => $task->id]);
    }

    public function test_staff_creator_cannot_delete_once_a_review_has_started(): void
    {
        $task = $this->pendingTaskOf($this->staff);
        $task->reviews()->update(['status' => 'Received']);

        $this->assertFalse($this->deleteButtonShown($this->staff, $task));

        $this->actingAs($this->staff)->delete(route('tasks.destroy', $task))->assertForbidden();
        $this->assertNotSoftDeleted('tasks', ['id' => $task->id]);
    }

    /**
     * A routing slip past Pending (Dispatched) also counts as started.
     */
    public function test_staff_creator_cannot_delete_once_a_routing_is_dispatched(): void
    {
        $task = $this->pendingTaskOf($this->staff);

        TaskRouting::create([
            'task_id' => $task->id,
            'destination_type' => 'office',
            'destination_id' => $this->ids['odg'],
            'review_order' => 1,
            'status' => 'Dispatched',
            'qr_token' => 'qr-delete-'.$task->id,
        ]);

        $this->actingAs($this->staff)->delete(route('tasks.destroy', $task))->assertForbidden();
        $this->assertNotSoftDeleted('tasks', ['id' => $task->id]);
    }

    public function test_staff_creator_cannot_delete_a_task_in_progress(): void
    {
        // overdueTask: created by Jamal, In Progress.
        $this->assertFalse($this->deleteButtonShown($this->staff, $this->overdueTask));

        $this->actingAs($this->staff)->delete(route('tasks.destroy', $this->overdueTask))->assertForbidden();
    }

    /**
     * Being an assignee is not enough; only the creator may delete without tasks.delete.
     */
    public function test_staff_cannot_delete_someone_elses_pending_task(): void
    {
        $task = $this->pendingTaskOf($this->staff);
        $task->assignments()->create(['user_id' => $this->legalStaff->id, 'assignment_role' => 'Assignee']);

        $this->actingAs($this->legalStaff)->delete(route('tasks.destroy', $task))->assertForbidden();
        $this->assertNotSoftDeleted('tasks', ['id' => $task->id]);
    }

    /**
     * The not-started rule applies only to creators without tasks.delete.
     */
    public function test_division_head_with_tasks_delete_can_delete_started_task_in_division(): void
    {
        $task = $this->pendingTaskOf($this->staff);
        $task->reviews()->update(['status' => 'Completed']);

        $this->assertTrue($this->deleteButtonShown($this->divisionHead, $task));

        $this->actingAs($this->divisionHead)
            ->delete(route('tasks.destroy', $task))
            ->assertRedirect(route('tasks.index'));

        $this->assertSoftDeleted('tasks', ['id' => $task->id]);
    }

    /**
     * The list shows flash warnings and a confirm dialog (not window.confirm);
     * admins also get the deleted-tasks view with restore and permanent delete.
     */
    public function test_index_shows_flash_two_step_delete_and_admin_deleted_view(): void
    {
        $task = $this->pendingTaskOf($this->staff);

        $this->actingAs($this->staff)
            ->withSession(['warning' => '2 Drive files were left in the BROMS Drive folder.'])
            ->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('2 Drive files were left in the BROMS Drive folder.')
            ->assertSee('data-confirm-title="Delete TSK-', false)
            ->assertDontSee('confirm(', false)
            ->assertDontSee('Deleted tasks (');

        $task->delete();

        $this->actingAs($this->admin)
            ->get(route('tasks.index'))
            ->assertOk()
            ->assertSee('Deleted tasks (1)');

        $this->actingAs($this->admin)
            ->get(route('tasks.index', ['show' => 'deleted']))
            ->assertOk()
            ->assertSee('action="'.route('tasks.restore', $task->id).'"', false)
            ->assertSee('action="'.route('tasks.force-destroy', $task->id).'"', false)
            ->assertSee('Delete permanently');
    }
}
