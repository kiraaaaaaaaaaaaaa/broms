<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskReview;
use App\Models\User;

/**
 * Step 5 module pass for the task lists and pages: rows per page 5/10/50
 * and <x-pagination> on All tasks, Assigned to me and Waiting for my
 * review (paged in memory), column toggles, one <h1>, searchable / live
 * search dropdowns and confirmation dialogs on the task page.
 * Fixtures: ReportTestCase (Jamal Usman, Staff, has 2 tasks under PAP-T-001).
 */
class TaskListsTest extends ReportTestCase
{
    /**
     * Adds $count Pending PAP-T-001 tasks for $assignee (default: Jamal), due
     * 10, 11, 12... days from now.
     */
    private function makeTasks(int $count, ?User $assignee = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->makeTask($this->papRod, $assignee ?? $this->staff, 'Pending', now()->addDays(10 + $i));
        }
    }

    /** A review forwarded to $reviewer, so it waits on them now. */
    private function forwardedReview(User $reviewer, int $dueInDays): Task
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'For Review', now()->addDays($dueInDays));

        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $reviewer->id, 'review_order' => 1, 'status' => 'Pending']);
        TaskActivityLog::create([
            'task_id' => $task->id,
            'user_id' => $this->staff->id,
            'action' => 'Workflow Group Forwarded',
            'details' => ['review_order' => 1],
        ]);

        return $task;
    }

    /* ------------------------------------------------------------------
     | All tasks
     * ------------------------------------------------------------------ */

    /**
     * A per_page outside 5/10/50 falls back to 10.
     */
    public function test_task_list_rows_per_page_and_pager(): void
    {
        $this->makeTasks(20);
        $total = Task::count();

        $five = $this->actingAs($this->admin)->get(route('tasks.index', ['per_page' => 5]))->assertOk();
        $five->assertViewHas('tasks', fn ($tasks) => $tasks->count() === 5 && $tasks->perPage() === 5);
        $html = $five->getContent();
        $this->assertStringContainsString('Showing 1–5 of '.$total.' tasks', $html);
        $this->assertStringContainsString('<option value="5" selected>5</option>', $html);
        $this->assertStringContainsString('<nav class="pager" aria-label="Pagination">', $html);
        $this->assertStringNotContainsString('task-index-pagination', $html);

        $this->actingAs($this->admin)->get(route('tasks.index', ['per_page' => 50]))
            ->assertViewHas('tasks', fn ($tasks) => $tasks->count() === $total);

        foreach (['100000', 'abc', '15'] as $bad) {
            $this->actingAs($this->admin)->get(route('tasks.index', ['per_page' => $bad]))
                ->assertOk()
                ->assertViewHas('tasks', fn ($tasks) => $tasks->perPage() === 10);
        }
    }

    public function test_task_list_filters_keep_rows_per_page(): void
    {
        $this->makeTasks(12);

        $html = $this->actingAs($this->admin)
            ->get(route('tasks.index', ['pap' => $this->papRod->id, 'open' => 1, 'per_page' => 5, 'page' => 2]))
            ->assertOk()
            ->getContent();

        // The filter form sends the page size along; the page number is dropped.
        preg_match('/<form method="GET" action="[^"]*" class="tasks-filter"[^>]*>(.*?)<\/form>/s', $html, $m);
        $this->assertNotEmpty($m, 'filter form');
        $this->assertStringContainsString('<input type="hidden" name="per_page" value="5">', $m[1]);
        $this->assertStringNotContainsString('name="page"', $m[1]);

        // Removing a chip and Reset keep the page size too.
        $this->assertStringContainsString('href="'.e(route('tasks.index', ['pap' => $this->papRod->id, 'per_page' => 5])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('tasks.index', ['per_page' => 5])).'" class="btn btn--secondary btn--sm"', $html);

        // The rows-per-page form keeps the filters.
        preg_match('/<form method="GET" action="[^"]*" class="table-pagination__size" data-per-page-form>(.*?)<\/form>/s', $html, $p);
        $this->assertStringContainsString('<input type="hidden" name="pap" value="'.$this->papRod->id.'">', $p[1]);
        $this->assertStringContainsString('<input type="hidden" name="open" value="1">', $p[1]);
    }

    /**
     * The Overdue and Open quick links carry the current page size.
     */
    public function test_task_list_quick_links_and_views_keep_rows_per_page(): void
    {
        $html = $this->actingAs($this->admin)
            ->get(route('tasks.index', ['per_page' => 50]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('href="'.e(route('tasks.index', ['overdue' => 1, 'per_page' => 50])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('tasks.index', ['open' => 1, 'per_page' => 50])).'"', $html);
    }

    public function test_task_list_has_column_toggle_searchable_filters_and_one_h1(): void
    {
        $html = $this->actingAs($this->admin)->get(route('tasks.index'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<table class="table tasks-table" data-table-id="tasks" data-col-toggle>', $html);
        $this->assertStringContainsString('<th scope="col" data-col="task" data-col-required>Task</th>', $html);
        $this->assertStringContainsString('data-col="actions" data-col-label="Actions" data-col-required', $html);
        $this->assertStringContainsString('data-col="progress" data-col-priority="low"', $html);
        $this->assertMatchesRegularExpression('/<div class="col-toggle" data-col-toggle-for="tasks" hidden>/', $html);
        $this->assertStringContainsString('<h2 class="tasks-list__count" id="task-list-count">', $html);

        foreach (['task_status_filter', 'task_assignee_filter', 'task_pap_filter', 'task_division_filter'] as $id) {
            $this->assertMatchesRegularExpression('/<select id="'.$id.'" name="[a-z]+" data-searchable>/', $html, $id);
        }
    }

    /**
     * Restore and permanent delete on the admin deleted-tasks list both open a confirmation dialog.
     */
    public function test_deleted_tasks_list_confirms_restore_and_delete(): void
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'Pending', now()->addDays(3));
        $task->delete();

        $html = $this->actingAs($this->admin)->get(route('tasks.index', ['show' => 'deleted']))->assertOk()->getContent();

        $this->assertStringContainsString('data-table-id="tasks-deleted"', $html);
        preg_match('/<form action="'.preg_quote(route('tasks.restore', $task->id), '/').'" method="POST"(.*?)>/s', $html, $m);
        $this->assertNotEmpty($m, 'restore form');
        $this->assertStringContainsString('data-confirm', $m[1]);
        $this->assertStringContainsString('data-confirm-title="Restore '.$task->controlNumber().'?"', $m[1]);

        $this->assertMatchesRegularExpression('/action="'.preg_quote(route('tasks.force-destroy', $task->id), '/').'"\s+class="x-confirm"[^>]*data-confirm/s', $html);
    }

    /* ------------------------------------------------------------------
     | My Work > Assigned to me
     * ------------------------------------------------------------------ */

    /**
     * Jamal's 14 tasks (2 fixtures + 12 added) paged five at a time.
     */
    public function test_my_tasks_rows_per_page_column_toggle_and_links_keep_page_size(): void
    {
        $this->makeTasks(12);

        $response = $this->actingAs($this->staff)
            ->get(route('my-work.tasks', ['view' => 'all', 'per_page' => 5]))
            ->assertOk()
            ->assertViewHas('tasks', fn ($tasks) => $tasks->count() === 5 && $tasks->total() === 14);

        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('Showing 1–5 of 14 tasks', $html);
        $this->assertStringContainsString('data-table-id="my-tasks" data-col-toggle', $html);
        $this->assertStringContainsString('data-col-toggle-for="my-tasks"', $html);
        // View tabs and status chips keep the rows per page.
        $this->assertStringContainsString('href="'.e(route('my-work.tasks', ['view' => 'overdue', 'per_page' => 5])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('my-work.tasks', ['view' => 'all', 'status' => 'Pending', 'per_page' => 5])).'"', $html);
    }

    /* ------------------------------------------------------------------
     | My Work > Waiting for my review (paged in memory)
     * ------------------------------------------------------------------ */

    /**
     * Twelve reviews waiting on the supervisor, due in 1 to 12 days.
     */
    public function test_my_reviews_are_paged_and_the_header_counts_all_of_them(): void
    {
        $tasks = collect(range(1, 12))->map(fn ($i) => $this->forwardedReview($this->supervisor, $i));

        $first = $this->actingAs($this->supervisor)->get(route('my-work.reviews'))->assertOk();
        $first->assertViewHas('reviews', fn ($reviews) => $reviews->count() === 10 && $reviews->total() === 12);
        $html = $first->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<strong>12</strong> waiting on you', $html);
        $this->assertStringContainsString('12 tasks to review', $html);
        $this->assertStringContainsString('Showing 1–10 of 12 tasks', $html);
        $this->assertStringContainsString('data-table-id="my-reviews" data-col-toggle', $html);
        $this->assertStringContainsString(e(route('my-work.reviews', ['page' => 2])), $html);
        // Soonest due first: the task due in 1 day leads, the 11th is on page 2.
        $this->assertStringContainsString($tasks[0]->controlNumber(), $html);
        $this->assertStringNotContainsString($tasks[11]->controlNumber().'<', $html);

        $this->actingAs($this->supervisor)->get(route('my-work.reviews', ['page' => 2]))
            ->assertOk()
            ->assertViewHas('reviews', fn ($reviews) => $reviews->count() === 2 && $reviews->currentPage() === 2)
            ->assertSee($tasks[11]->controlNumber());

        $this->actingAs($this->supervisor)->get(route('my-work.reviews', ['per_page' => 5, 'page' => 3]))
            ->assertOk()
            ->assertViewHas('reviews', fn ($reviews) => $reviews->count() === 2 && $reviews->perPage() === 5)
            ->assertSee('Showing 11–12 of 12 tasks');

        // A page past the end shows the last page.
        $this->actingAs($this->supervisor)->get(route('my-work.reviews', ['page' => 99]))
            ->assertOk()
            ->assertViewHas('reviews', fn ($reviews) => $reviews->currentPage() === 2);
    }

    /* ------------------------------------------------------------------
     | Task page
     * ------------------------------------------------------------------ */

    public function test_task_page_review_action_asks_for_confirmation(): void
    {
        $task = $this->forwardedReview($this->supervisor, 3);
        $review = $task->reviews()->firstOrFail();

        $html = $this->actingAs($this->supervisor)->get(route('tasks.show', $task))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        // One form per decision (Approve, Return with remarks, Mark as
        // received), opened from the Next step bar, each confirmed first.
        preg_match_all('/<form action="'.preg_quote(route('tasks.reviews.reviewer-action', [$task->id, $review->id]), '/').'"(.*?)>/s', $html, $m);
        $this->assertGreaterThanOrEqual(2, count($m[1]), 'review action forms');
        foreach ($m[1] as $attributes) {
            $this->assertStringContainsString('data-confirm', $attributes);
        }
        $this->assertStringContainsString('<input type="hidden" name="status" value="Completed">', $html);
        $this->assertStringContainsString('<input type="hidden" name="status" value="Returned">', $html);
        $this->assertStringContainsString('data-confirm-title="Approve and complete your review?"', $html);
        $this->assertStringContainsString('data-confirm-title="Return this task to the assignee?"', $html);
        $this->assertStringContainsString('data-confirm-tone="warning"', $html);
    }

    /**
     * People pickers use live search (lookup.users) only for users allowed to
     * use it; otherwise the full list is searched in the browser.
     */
    public function test_task_page_pickers_search_and_lists_page_on_the_client(): void
    {
        // Jamal (Staff, tasks.create) created the overdue task: the edit
        // dialog's people pickers search the server and list only who is chosen.
        $html = $this->actingAs($this->staff)->get(route('tasks.show', $this->overdueTask))->assertOk()->getContent();

        $this->assertStringContainsString('id="edit_assigned_users" multiple required size="7"', $html);
        $this->assertMatchesRegularExpression('/id="edit_assigned_users"[^>]*data-remote="'.preg_quote(route('lookup.users'), '/').'"/s', $html);
        $this->assertMatchesRegularExpression('/id="edit_primary_assignee_id"[^>]*data-remote="'.preg_quote(route('lookup.users'), '/').'"/s', $html);
        $this->assertStringNotContainsString('<option value="'.$this->legalStaff->id.'"', $html);
        $this->assertMatchesRegularExpression('/id="edit_pap_id"[^>]*data-searchable/s', $html);
        // Growing lists page on the client.
        $this->assertStringContainsString('data-client-page="10" data-client-page-label="assigned personnel"', $html);

        // Without access to the live search, the full list is searched in the browser.
        Role::where('name', 'Staff')->firstOrFail()->permissions()->detach(
            Permission::where('name', 'tasks.create')->value('id')
        );

        $html = $this->actingAs($this->staff->fresh())->get(route('tasks.show', $this->overdueTask))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/id="edit_assigned_users"[^>]*data-remote/s', $html);
        $this->assertMatchesRegularExpression('/id="edit_assigned_users"[^>]*data-searchable/s', $html);
        $this->assertStringContainsString('<option value="'.$this->legalStaff->id.'"', $html);
    }

    /**
     * Without edit rights on the task, neither the edit form nor its user and PAP lists are loaded.
     */
    public function test_task_page_without_edit_rights_loads_no_edit_lists(): void
    {
        $this->actingAs($this->admin)
            ->get(route('tasks.show', $this->overdueTask))
            ->assertOk()
            ->assertViewHas('users', fn ($users) => $users->isEmpty())
            ->assertViewHas('paps', fn ($paps) => $paps->isEmpty())
            ->assertDontSee('id="edit-task-form"', false);
    }

    public function test_reassign_picker_is_searchable_and_confirmed(): void
    {
        $task = $this->makeTask($this->papRod, $this->supervisor, 'In Progress', now()->addDays(4));

        $html = $this->actingAs($this->supervisor)->get(route('tasks.show', $task))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select name="new_assignee_id" id="new_assignee_id" required data-searchable/', $html);
        // The Reassign dialog (Next step bar) confirms before saving.
        $this->assertMatchesRegularExpression('/action="'.preg_quote(route('tasks.reassign', $task->id), '/').'"[^>]*id="reassign-task-form"[^>]*data-confirm/s', $html);
        $this->assertStringContainsString('data-modal-open="reassign-task"', $html);
    }

    public function test_create_form_dropdowns_are_searchable(): void
    {
        $html = $this->actingAs($this->staff)->get(route('tasks.create'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));

        foreach (['pap_id', 'pap_activity_id', 'task_type_id'] as $id) {
            $this->assertMatchesRegularExpression('/id="'.$id.'"[^>]*data-searchable/', $html, $id);
        }

        // People pickers search active accounts on the server as you type.
        foreach (['assigned_users', 'primary_assignee_id'] as $id) {
            $this->assertMatchesRegularExpression('/id="'.$id.'"[^>]*data-remote="'.preg_quote(route('lookup.users'), '/').'"/', $html, $id);
        }

        $this->assertStringNotContainsString('Hold Ctrl', $html);
    }
}
