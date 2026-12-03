<?php

namespace Tests\Feature;

use App\Models\DocumentLink;
use App\Models\PapActivity;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskReview;
use App\Models\TaskType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Step 19, detail pages redesign: <x-tabs> on the PAP, activity and task
 * pages (deep links, no-JS fallback), the summary header, the task review
 * stepper and "Next step" bar, hidden controls on finished tasks, task
 * comments, PAP document link / unlink, and no N+1 queries.
 *
 * Fixtures (ReportTestCase): PAP-T-001 (ROD) with activity "Tax Caravan
 * Cotabato", Jamal's overdue In Progress task and his Completed task.
 */
class DetailPagesTest extends ReportTestCase
{
    /**
     * The fixture activity "Tax Caravan Cotabato" under PAP-T-001.
     */
    private function activity(): PapActivity
    {
        return PapActivity::where('title', 'Tax Caravan Cotabato')->firstOrFail();
    }

    /**
     * Runs $callback and returns how many database queries it issued.
     * Each call registers another DB::listen() listener with its own
     * counter; earlier listeners keep running, but only this call's count
     * is returned.
     */
    private function countQueries(callable $callback): int
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        $callback();

        return $count;
    }

    /**
     * Inserts a received incoming document held by ROD and uploaded by the
     * ROD staff user, and returns its id; $attributes override the defaults.
     */
    private function insertDocument(array $attributes = []): int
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
     * A task in review: order 1 done, order 2 forwarded to $reviewer (current), order 3 not reached.
     *
     * The "Workflow Group Forwarded" log rows for orders 1 and 2 are what mark
     * those groups as reached.
     */
    private function taskInReview(User $reviewer): Task
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'For Review', now()->addDays(5));

        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 1, 'status' => 'Completed', 'remarks' => 'Figures checked', 'reviewed_at' => now()->subDay()]);
        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $reviewer->id, 'review_order' => 2, 'status' => 'Pending']);
        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $this->sectorHead->id, 'review_order' => 3, 'status' => 'Pending']);

        foreach ([1, 2] as $order) {
            TaskActivityLog::create([
                'task_id' => $task->id,
                'user_id' => $this->staff->id,
                'action' => 'Workflow Group Forwarded',
                'details' => ['review_order' => $order],
            ]);
        }

        return $task;
    }

    /* ------------------------------------------------------------------
     | <x-tabs>
     * ------------------------------------------------------------------ */

    public function test_pap_page_renders_every_tab_for_permitted_roles(): void
    {
        foreach ([$this->admin, $this->sectorHead, $this->divisionHead, $this->supervisor] as $user) {
            $html = $this->actingAs($user)->get(route('paps.show', $this->papRod))->assertOk()->getContent();

            $this->assertSame(1, substr_count($html, '<h1'), $user->name);
            $this->assertStringContainsString('aria-label="PAP sections"', $html);

            foreach (['info', 'activities', 'budget', 'tasks', 'documents', 'history'] as $key) {
                $this->assertStringContainsString('id="tab-'.$key.'-tab"', $html, "{$user->name}: tab {$key}");
                $this->assertStringContainsString('id="tab-'.$key.'"', $html, "{$user->name}: panel {$key}");
            }

            // Counts in the tab labels; the summary header.
            $this->assertMatchesRegularExpression('/<span class="x-tabs__label">Tasks<\/span>\s*<span class="x-tabs__count"><span class="visually-hidden">\(<\/span>2<span class="visually-hidden">\)<\/span><\/span>/', $html);
            $this->assertStringContainsString('aria-label="PAP summary"', $html);
            $this->assertStringContainsString('aria-label="Copy PAP code PAP-T-001"', $html);
            $this->assertStringContainsString('Budget used (allotment obligated)', $html);
            $this->assertStringContainsString('data-print-page', $html);
        }
    }

    public function test_tab_deep_link_marks_the_right_tab_and_falls_back_safely(): void
    {
        $html = $this->actingAs($this->divisionHead)->get(route('paps.show', ['pap' => $this->papRod, 'tab' => 'budget']))->assertOk()->getContent();

        $this->assertStringContainsString('data-tabs="pap"', $html);
        $this->assertStringContainsString('data-tabs-active="budget"', $html);
        $this->assertStringContainsString('data-tabs-explicit', $html);
        $this->assertMatchesRegularExpression('/id="tab-budget-tab"\s+data-tab="budget"\s+class="x-tabs__tab is-active"\s+aria-current="true"/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="tab-info-tab"[^>]*is-active/', $html);

        // An unknown tab opens the first one and is not "explicit".
        $html = $this->actingAs($this->divisionHead)->get(route('paps.show', ['pap' => $this->papRod, 'tab' => 'nope']))->assertOk()->getContent();
        $this->assertStringContainsString('data-tabs-active="info"', $html);
        $this->assertStringNotContainsString('data-tabs-explicit', $html);

        // An array-valued tab param must not cause an error.
        $this->actingAs($this->divisionHead)->get(route('paps.show', $this->papRod).'?tab[]=x')->assertOk();

        // The task and activity pages too.
        $this->actingAs($this->staff)->get(route('tasks.show', ['task' => $this->overdueTask, 'tab' => 'history']))
            ->assertOk()->assertSee('data-tabs-active="history"', false);
        $this->actingAs($this->divisionHead)->get(route('activities.show', ['activity' => $this->activity(), 'tab' => 'timeline']))
            ->assertOk()->assertSee('data-tabs-active="timeline"', false);
    }

    public function test_tabs_work_without_javascript_as_stacked_sections(): void
    {
        $html = $this->actingAs($this->divisionHead)->get(route('paps.show', $this->papRod))->assertOk()->getContent();

        // Plain links to each section (?tab= reload + #anchor), inside a nav.
        $this->assertStringContainsString('<nav class="x-tabs__nav" aria-label="PAP sections">', $html);
        $this->assertStringContainsString('href="'.e(route('paps.show', ['pap' => $this->papRod, 'tab' => 'budget'])).'#tab-budget"', $html);
        // Every panel is rendered and none is hidden on the server; each has its own heading.
        $this->assertDoesNotMatchRegularExpression('/data-tab-panel="[a-z]+"[^>]*\shidden/', $html);
        $this->assertStringContainsString('<h2 class="x-tabs__panel-title" id="tab-tasks-title">Tasks</h2>', $html);
        // ARIA tab roles are added by js/tabs.js, never sent without it.
        $this->assertStringNotContainsString('role="tablist"', $html);
        $this->assertStringContainsString('js/tabs.js', $html);
        $this->assertSame(1, substr_count($html, 'js/tabs.js'));
        // The summary information is printed.
        $this->assertMatchesRegularExpression('/id="tab-info"\s+data-tab-panel="info"\s+aria-labelledby="tab-info-title"\s+data-tab-print/', $html);
    }

    /* ------------------------------------------------------------------
     | PAP page
     * ------------------------------------------------------------------ */

    public function test_pap_tasks_tab_filters_and_prefills_new_task(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('paps.show', ['pap' => $this->papRod, 'tab' => 'tasks', 'task_status' => 'completed']))
            ->assertOk()
            ->assertSee('Showing 1 of 2 tasks')
            ->getContent();

        // Rows in the Tasks table link with from=pap (History lists every task as text).
        $rowLink = fn (Task $task) => 'href="'.e(route('tasks.show', ['task' => $task, 'from' => 'pap:'.$this->papRod->id])).'">';
        $this->assertStringContainsString($rowLink($this->completedTask), $html);
        $this->assertStringNotContainsString($rowLink($this->overdueTask), $html);

        $this->assertStringContainsString('<option value="completed" selected>Completed</option>', $html);

        $this->actingAs($this->divisionHead)
            ->get(route('paps.show', ['pap' => $this->papRod, 'tab' => 'tasks', 'task_q' => 'zzz-nothing']))
            ->assertOk()
            ->assertSee('No tasks match these filters');

        // "New task" opens the create form on this PAP.
        $this->actingAs($this->divisionHead)
            ->get(route('paps.show', $this->papRod))
            ->assertSee('href="'.e(route('tasks.create', ['pap_id' => $this->papRod->id, 'from' => 'pap:'.$this->papRod->id])).'"', false);
    }

    public function test_pap_documents_can_be_linked_and_unlinked_from_the_pap_page(): void
    {
        $documentId = $this->insertDocument(['document_code' => 'I-2026-11-0201', 'subject' => 'Mapping enumerator list']);

        $this->actingAs($this->staff)
            ->get(route('paps.show', ['pap' => $this->papRod, 'tab' => 'documents']))
            ->assertOk()
            ->assertSee('action="'.route('paps.documents.link', $this->papRod).'"', false)
            ->assertSee('data-remote="'.route('lookup.documents').'"', false);

        $this->actingAs($this->staff)
            ->post(route('paps.documents.link', $this->papRod), ['document_id' => $documentId])
            ->assertRedirect(route('paps.show', ['pap' => $this->papRod, 'tab' => 'documents']).'#tab-documents');

        $this->assertTrue(DocumentLink::where(['document_id' => $documentId, 'related_type' => 'pap', 'related_id' => $this->papRod->id])->exists());

        $html = $this->actingAs($this->staff)->get(route('paps.show', $this->papRod))->assertOk()->getContent();
        $this->assertStringContainsString('Mapping enumerator list', $html);
        $this->assertMatchesRegularExpression('/action="'.preg_quote(route('paps.documents.unlink', [$this->papRod, $documentId]), '/').'"\s+data-confirm/', $html);

        // Someone outside the PAP's scope cannot link or unlink.
        $this->actingAs($this->legalStaff)
            ->post(route('paps.documents.link', $this->papRod), ['document_id' => $documentId])
            ->assertForbidden();
        $this->actingAs($this->legalStaff)
            ->delete(route('paps.documents.unlink', [$this->papRod, $documentId]))
            ->assertForbidden();

        // A document the user cannot open is refused with a message.
        $hidden = $this->insertDocument([
            'document_code' => 'I-2026-11-0202',
            'uploaded_by' => $this->legalStaff->id,
            'holder_office_id' => $this->ids['odg'],
            'holder_division_id' => $this->ids['ld'],
            'owner_office_id' => $this->ids['odg'],
            'owner_division_id' => $this->ids['ld'],
        ]);
        $this->actingAs($this->staff)
            ->post(route('paps.documents.link', $this->papRod), ['document_id' => $hidden])
            ->assertSessionHasErrors('document_id');
        $this->assertFalse(DocumentLink::where('document_id', $hidden)->exists());

        $this->actingAs($this->staff)
            ->delete(route('paps.documents.unlink', [$this->papRod, $documentId]))
            ->assertRedirect(route('paps.show', ['pap' => $this->papRod, 'tab' => 'documents']).'#tab-documents');

        $this->assertFalse(DocumentLink::where('document_id', $documentId)->exists());
    }

    public function test_pap_documents_tab_lists_every_linked_document_and_unlinks_older_ones(): void
    {
        // 30 documents linked directly to the PAP, oldest first.
        $ids = [];
        for ($i = 0; $i < 30; $i++) {
            $ids[] = $id = $this->insertDocument([
                'document_code' => sprintf('I-2026-11-%04d', 300 + $i),
                'subject' => 'Linked letter '.$i,
                'created_at' => now()->subDays(40 - $i),
            ]);
            DocumentLink::create(['document_id' => $id, 'related_type' => 'pap', 'related_id' => $this->papRod->id]);
        }

        $html = $this->actingAs($this->staff)
            ->get(route('paps.show', ['pap' => $this->papRod, 'tab' => 'documents']))
            ->assertOk()
            ->getContent();

        // The true count, not the newest 25.
        $this->assertMatchesRegularExpression('/Linked documents\s*<\/span>\s*<span class="x-tabs__count"><span class="visually-hidden">\(<\/span>30</', $html);

        // The oldest direct link is listed and can be unlinked here.
        $this->assertStringContainsString('Linked letter 0', $html);
        $this->assertStringContainsString('action="'.route('paps.documents.unlink', [$this->papRod, $ids[0]]).'"', $html);
    }

    // A budget_success (or budget_error) flash means the user came from a budget form, so that tab opens.
    public function test_pap_page_opens_the_budget_tab_after_a_budget_change(): void
    {
        $this->actingAs($this->divisionHead)
            ->withSession(['budget_success' => 'Budget line added.'])
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->assertSee('data-tabs-active="budget"', false)
            ->assertSee('data-tabs-explicit', false);
    }

    /* ------------------------------------------------------------------
     | Activity page
     * ------------------------------------------------------------------ */

    public function test_activity_page_tabs_and_document_readiness_checklist(): void
    {
        // One completed Concept Note task under the activity: 1 of the 4 readiness documents is ready.
        $conceptNote = TaskType::create(['title' => 'Concept Note', 'is_active' => true]);
        $task = $this->makeTask($this->papRod, $this->staff, 'Completed', now()->subDays(2), $this->activity()->id, now()->subDay());
        $task->update(['task_type_id' => $conceptNote->id]);

        $html = $this->actingAs($this->divisionHead)->get(route('activities.show', $this->activity()))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('aria-label="Activity sections"', $html);

        foreach (['details', 'tasks', 'documents', 'timeline'] as $key) {
            $this->assertStringContainsString('id="tab-'.$key.'"', $html, $key);
        }

        $this->assertStringContainsString('aria-label="Document readiness: 1 of 4 ready"', $html);
        $this->assertMatchesRegularExpression('/x-checklist__item--done">.*?Concept Note/s', $html);
        $this->assertMatchesRegularExpression('/x-checklist__item--missing">.*?APF/s', $html);
        $this->assertStringContainsString('Create the APF task', $html);
        $this->assertStringContainsString('Task created', $html);
    }

    /* ------------------------------------------------------------------
     | Task page
     * ------------------------------------------------------------------ */

    public function test_task_page_tabs_header_and_next_step_for_the_assignee(): void
    {
        $html = $this->actingAs($this->staff)->get(route('tasks.show', $this->overdueTask))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('aria-label="Task sections"', $html);

        foreach (['overview', 'files', 'review', 'comments', 'history'] as $key) {
            $this->assertStringContainsString('id="tab-'.$key.'"', $html, $key);
        }

        // Header: control number with Copy, status, overdue due date, PAP badge, avatars.
        $this->assertStringContainsString('aria-label="Copy task number '.$this->overdueTask->controlNumber().'"', $html);
        $this->assertMatchesRegularExpression('/<time datetime="[0-9-]+"\s+class="tnum is-overdue">/', $html);
        $this->assertStringContainsString('Overdue by 5 days', $html);
        $this->assertStringContainsString('<span class="tag">PAP-based</span>', $html);
        $this->assertStringContainsString('class="x-avatar x-avatar--primary" aria-hidden="true">JU</span>', $html);

        // Next step: the bar is there; uploads and editing are open.
        $this->assertStringContainsString('id="nextStepTitle"', $html);
        $this->assertStringContainsString('name="attachment"', $html);
        $this->assertStringContainsString('data-modal-open="edit-task"', $html);
        // Old "On this page" jump links are gone (tabs replace them).
        $this->assertStringNotContainsString('aria-label="On this page"', $html);
    }

    public function test_completed_task_hides_edit_upload_and_reassign(): void
    {
        // A completed task assigned to the Supervisor, who could otherwise edit and reassign it.
        $task = $this->makeTask($this->papRod, $this->supervisor, 'Completed', now()->subDays(3), null, now()->subDay());

        $html = $this->actingAs($this->supervisor)->get(route('tasks.show', $task))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-modal-open="edit-task"', $html);
        $this->assertStringNotContainsString('id="edit-task-form"', $html);
        $this->assertStringNotContainsString('name="attachment"', $html);
        $this->assertStringNotContainsString('data-modal-open="reassign-task"', $html);
        $this->assertStringNotContainsString('action="'.route('tasks.reassign', $task->id).'"', $html);
        $this->assertStringNotContainsString('action="'.route('tasks.start', $task->id).'"', $html);
        $this->assertStringContainsString('Next step: This task is completed', $html);
        $this->assertStringContainsString('New attachments can no longer be uploaded', $html);

        // The same supervisor's open task offers Reassign in the Next step bar.
        $open = $this->makeTask($this->papRod, $this->supervisor, 'In Progress', now()->addDays(3));
        $html = $this->actingAs($this->supervisor)->get(route('tasks.show', $open))->assertOk()->getContent();
        $this->assertStringContainsString('data-modal-open="reassign-task"', $html);
        $this->assertMatchesRegularExpression('/id="reassign-task-form"\s+data-confirm/', $html);
    }

    public function test_review_stepper_shows_each_step_state(): void
    {
        $reviewer = $this->divisionHead;
        $task = $this->taskInReview($reviewer);

        $html = $this->actingAs($reviewer)->get(route('tasks.show', $task))->assertOk()->getContent();

        preg_match_all('/class="x-stepper__step x-stepper__step--([a-z]+)"/', $html, $states);
        $this->assertSame(['done', 'current', 'pending'], $states[1]);
        $this->assertStringContainsString('aria-current="step"', $html);
        $this->assertStringContainsString('Figures checked', $html);

        // The current reviewer's Next step: Approve, Return with remarks, Mark as received.
        $this->assertStringContainsString('Next step: Your review is needed', $html);
        $this->assertStringContainsString('data-modal-open="review-approve"', $html);
        $this->assertStringContainsString('data-modal-open="review-return"', $html);
        $this->assertStringContainsString('data-modal-open="review-received"', $html);
        $this->assertStringContainsString('class="x-stepper__person is-me"', $html);

        // Another reviewer (not their turn) gets no review actions.
        $html = $this->actingAs($this->sectorHead)->get(route('tasks.show', $task))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-modal-open="review-approve"', $html);
        $this->assertStringNotContainsString(route('tasks.reviews.reviewer-action', [$task->id, $task->reviews()->where('reviewer_id', $this->sectorHead->id)->value('id')]), $html);

        // A returned step shows as returned.
        $task->reviews()->where('review_order', 2)->update(['status' => 'Returned', 'remarks' => 'Fix the totals']);
        $html = $this->actingAs($this->staff)->get(route('tasks.show', $task))->assertOk()->getContent();
        preg_match_all('/class="x-stepper__step x-stepper__step--([a-z]+)"/', $html, $states);
        $this->assertSame(['done', 'returned', 'pending'], $states[1]);
    }

    // The Approve dialog posts to the existing reviewer-action endpoint.
    public function test_approve_from_the_next_step_dialog_still_works(): void
    {
        $task = $this->taskInReview($this->divisionHead);
        $review = $task->reviews()->where('reviewer_id', $this->divisionHead->id)->firstOrFail();

        $this->actingAs($this->divisionHead)
            ->put(route('tasks.reviews.reviewer-action', [$task->id, $review->id]), ['status' => 'Completed', 'remarks' => 'Looks right'])
            ->assertRedirect();

        $this->assertSame('Completed', $review->fresh()->status);
    }

    public function test_blank_review_remarks_reopen_the_same_dialog_with_the_error(): void
    {
        $task = $this->taskInReview($this->divisionHead);
        $review = $task->reviews()->where('reviewer_id', $this->divisionHead->id)->firstOrFail();

        $html = $this->actingAs($this->divisionHead)
            ->from(route('tasks.show', $task))
            ->followingRedirects()
            ->put(route('tasks.reviews.reviewer-action', [$task->id, $review->id]), ['status' => 'Returned', 'remarks' => '   ', '_dialog' => 'review-return'])
            ->assertOk()
            ->getContent();

        $this->assertSame('Pending', $review->fresh()->status);
        $this->assertMatchesRegularExpression('/<dialog id="review-return"[^>]*data-open-on-load/', $html);
        $this->assertDoesNotMatchRegularExpression('/<dialog id="review-approve"[^>]*data-open-on-load/', $html);
        $this->assertStringContainsString('id="review-return-remarks-error"', $html);
        $this->assertMatchesRegularExpression('/id="review-return-remarks"[^>]*aria-invalid="true"/', $html);
    }

    public function test_blank_forwarding_remarks_reopen_the_forward_dialog_with_typed_text_kept(): void
    {
        // An open task whose only review step has order 3, to check the "Step N" numbering.
        $task = $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->addDays(5));
        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 3, 'status' => 'Pending']);

        $page = $this->actingAs($this->staff)->get(route('tasks.show', $task))->assertOk()->getContent();
        $this->assertStringContainsString('id="forward-task"', $page);
        // Plain "Step N" wording, numbered like the Review tab (order 3 is Step 1).
        $this->assertStringContainsString('Forward to Step 1?', $page);
        $this->assertStringNotContainsString('sequence', $page);

        // Remarks over the 2000-character limit fail validation.
        $html = $this->actingAs($this->staff)
            ->from(route('tasks.show', $task))
            ->followingRedirects()
            ->post(route('tasks.submit-for-review', $task->id), ['remarks' => str_repeat('x', 2001), '_dialog' => 'forward-task'])
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<dialog id="forward-task"[^>]*data-open-on-load/', $html);
        $this->assertStringContainsString('id="forwarding_remarks_error"', $html);
        $this->assertStringContainsString(str_repeat('x', 2001).'</textarea>', $html);
    }

    public function test_next_step_bar_keeps_the_main_action_up_front_and_the_jump_target_at_the_top(): void
    {
        $task = $this->taskInReview($this->divisionHead);

        $html = $this->actingAs($this->divisionHead)->get(route('tasks.show', $task))->assertOk()->getContent();

        // My Work's "#forwarding" links land above the bar, not at the page end.
        $this->assertMatchesRegularExpression('/<span id="forwarding" class="x-next-step-anchor"><\/span>\s*<section id="next-step"/', $html);
        $this->assertMatchesRegularExpression('/<section id="next-step"[^>]*class="x-next-step x-next-step--sticky"/', $html);

        // Approve stays up front; Return and Mark as received fold under "More actions" on phones.
        $this->assertMatchesRegularExpression('/data-modal-open="review-approve".*data-next-step-more.*<div class="x-next-step__secondary" id="nextStepMore">.*data-modal-open="review-return".*data-modal-open="review-received"/s', $html);
        $this->assertStringContainsString('aria-controls="nextStepMore"', $html);
    }

    // Status changes, uploads and other log entries share one timeline on the History tab.
    public function test_history_is_one_merged_timeline(): void
    {
        TaskActivityLog::create([
            'task_id' => $this->overdueTask->id,
            'user_id' => $this->staff->id,
            'action' => 'Attachment Uploaded',
            'details' => ['file_name' => 'mapping.xlsx'],
        ]);

        $html = $this->actingAs($this->staff)->get(route('tasks.show', $this->overdueTask))->assertOk()->getContent();

        $this->assertStringContainsString('id="task-history"', $html);
        $this->assertSame(1, substr_count($html, 'id="taskTimeline"'));
        $this->assertStringContainsString('Attachment Uploaded', $html);
        $this->assertStringContainsString('mapping.xlsx', $html);
        $this->assertStringNotContainsString('acting as', $html);
    }

    public function test_task_comments_can_be_posted_by_people_who_can_open_the_task(): void
    {
        $this->actingAs($this->staff)
            ->get(route('tasks.show', $this->overdueTask))
            ->assertOk()
            ->assertSee('No comments yet')
            ->assertSee('action="'.route('tasks.comments.store', $this->overdueTask).'"', false);

        $this->actingAs($this->staff)
            ->post(route('tasks.comments.store', $this->overdueTask), ['comment' => "Uploaded the draft.\n<b>Please check</b>"])
            ->assertRedirect(route('tasks.show', ['task' => $this->overdueTask, 'tab' => 'comments']).'#task-comments');

        $this->assertSame(1, TaskComment::where('task_id', $this->overdueTask->id)->count());

        $this->actingAs($this->divisionHead)
            ->get(route('tasks.show', $this->overdueTask))
            ->assertOk()
            ->assertSee('Uploaded the draft.')
            ->assertSee('&lt;b&gt;Please check&lt;/b&gt;', false)
            ->assertDontSee('<b>Please check</b>', false);

        // Empty comment: error shown on the Comments tab.
        $this->actingAs($this->staff)
            ->from(route('tasks.show', $this->overdueTask))
            ->post(route('tasks.comments.store', $this->overdueTask), ['comment' => ''])
            ->assertSessionHasErrorsIn('comment', 'comment');

        $html = $this->actingAs($this->staff)
            ->from(route('tasks.show', $this->overdueTask))
            ->followingRedirects()
            ->post(route('tasks.comments.store', $this->overdueTask), ['comment' => ''])
            ->getContent();
        $this->assertStringContainsString('data-tabs-active="comments"', $html);
        $this->assertStringContainsString('Write your comment first.', $html);

        // Someone who cannot open the task cannot comment.
        $this->actingAs($this->legalStaff)
            ->post(route('tasks.comments.store', $this->overdueTask), ['comment' => 'Hello'])
            ->assertForbidden();
        $this->assertSame(1, TaskComment::where('task_id', $this->overdueTask->id)->count());
    }

    // A general task (kind general, no PAP) shows the General tag instead of the PAP badge.
    public function test_general_task_page_renders_with_null_pap(): void
    {
        $task = Task::create([
            'kind' => Task::KIND_GENERAL,
            'pap_id' => null,
            'title' => 'Update the office inventory list',
            'assigned_to' => $this->staff->id,
            'created_by' => $this->staff->id,
            'status_id' => DB::table('task_statuses')->where('name', 'In Progress')->value('id'),
            'priority' => 'High',
            'due_date' => now()->addDays(2)->toDateString(),
        ]);
        DB::table('task_assignments')->insert(['task_id' => $task->id, 'user_id' => $this->staff->id, 'assignment_role' => 'Primary']);

        $this->actingAs($this->staff)
            ->get(route('tasks.show', $task))
            ->assertOk()
            ->assertSee('tag--general', false)
            ->assertSee('General task (no PAP)')
            ->assertSee('Due in 2 days')
            ->assertDontSee('<span class="tag">PAP-based</span>', false);
    }

    /* ------------------------------------------------------------------
     | No N+1: query counts stay flat as the record grows
     * ------------------------------------------------------------------ */

    public function test_pap_page_query_count_does_not_grow_with_tasks_and_activities(): void
    {
        $measure = fn () => $this->countQueries(fn () => $this->actingAs($this->divisionHead)->get(route('paps.show', $this->papRod))->assertOk());

        $measure(); // warm caches (settings, permissions)
        $before = $measure();

        for ($i = 0; $i < 6; $i++) {
            $activity = PapActivity::create(['pap_id' => $this->papRod->id, 'title' => 'Extra activity '.$i, 'status' => 'Upcoming', 'start_date' => now()->addDays(10 + $i)->toDateString()]);
            $task = $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->addDays($i + 1), $activity->id);
            TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 1, 'status' => 'Pending']);

            // Documents linked straight to the PAP: each gets an Unlink check.
            $documentId = $this->insertDocument([
                'document_code' => sprintf('I-2026-11-%04d', 500 + $i),
                'owner_office_id' => $this->ids['ros'],
                'owner_division_id' => $this->ids['rod'],
            ]);
            DocumentLink::create(['document_id' => $documentId, 'related_type' => 'pap', 'related_id' => $this->papRod->id]);
        }

        $after = $measure();

        $this->assertLessThanOrEqual($before + 2, $after, "PAP page: {$before} queries before, {$after} after adding 6 tasks, activities and linked documents");
        $this->assertLessThan(80, $after);
    }

    public function test_activity_page_query_count_does_not_grow_with_tasks(): void
    {
        $measure = fn () => $this->countQueries(fn () => $this->actingAs($this->divisionHead)->get(route('activities.show', $this->activity()))->assertOk());

        $measure(); // warm caches (settings, permissions)
        $before = $measure();

        for ($i = 0; $i < 6; $i++) {
            $task = $this->makeTask($this->papRod, $this->staff, 'In Progress', now()->addDays($i + 1), $this->activity()->id);
            TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $this->supervisor->id, 'review_order' => 1, 'status' => 'Pending']);
        }

        $after = $measure();

        $this->assertLessThanOrEqual($before + 2, $after, "Activity page: {$before} queries before, {$after} after adding 6 tasks");
        $this->assertLessThan(60, $after);
    }

    public function test_task_page_query_count_does_not_grow_with_reviews_files_comments_and_history(): void
    {
        $task = $this->taskInReview($this->divisionHead);

        $measure = fn () => $this->countQueries(fn () => $this->actingAs($this->staff)->get(route('tasks.show', $task))->assertOk());

        $measure(); // warm caches (settings, permissions)
        $before = $measure();

        // Six people each add a review step, a comment, a log entry and a file.
        $people = [$this->supervisor, $this->divisionHead, $this->sectorHead, $this->admin, $this->legalStaff, $this->otherDivisionHead];

        foreach ($people as $i => $person) {
            TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $person->id, 'review_order' => 4 + $i, 'status' => 'Pending']);
            TaskComment::create(['task_id' => $task->id, 'user_id' => $person->id, 'comment' => 'Note '.$i]);
            TaskActivityLog::create(['task_id' => $task->id, 'user_id' => $person->id, 'action' => 'Status Updated', 'details' => ['previous_status' => 'Pending', 'new_status' => 'In Progress']]);
            TaskAttachment::create([
                'task_id' => $task->id,
                'uploaded_by' => $person->id,
                'original_name' => 'file-'.$i.'.pdf',
                'file_path' => 'tasks/file-'.$i.'.pdf',
                'file_size' => 2048,
                'mime_type' => 'application/pdf',
            ]);
        }

        $after = $measure();

        $this->assertLessThanOrEqual($before + 2, $after, "Task page: {$before} queries before, {$after} after adding 6 reviews, comments, logs and files");
        $this->assertLessThan(70, $after);
    }
}
