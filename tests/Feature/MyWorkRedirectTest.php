<?php

namespace Tests\Feature;

use App\Models\TaskActivityLog;
use App\Models\TaskReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * My Work hub: "Assigned to me" (formerly My Tasks) and "Waiting for my
 * review" (formerly the Action Center) live at /my-work/tasks and
 * /my-work/reviews. The old addresses, which stored notifications and
 * bookmarks still use, redirect permanently and keep the query string.
 *
 * Fixtures: ReportTestCase.
 */
class MyWorkRedirectTest extends ReportTestCase
{
    /**
     * The HTML of the My Work tab strip (<nav class="mw-hub-tabs">), or ''
     * when the page has none.
     */
    private function tabStrip(string $html): string
    {
        $start = strpos($html, '<nav class="mw-hub-tabs"');

        if ($start === false) {
            return '';
        }

        return substr($html, $start, strpos($html, '</nav>', $start) - $start);
    }

    /**
     * Creates a For Review task under PAP-T-001 whose first (and only)
     * review group has been forwarded to $reviewer, so it waits for them.
     */
    private function forwardReviewTo(User $reviewer): void
    {
        $task = $this->makeTask($this->papRod, $this->staff, 'For Review', now()->addDays(2));
        TaskReview::create(['task_id' => $task->id, 'reviewer_id' => $reviewer->id, 'review_order' => 1, 'status' => 'Pending']);
        TaskActivityLog::create([
            'task_id' => $task->id,
            'user_id' => $this->staff->id,
            'action' => 'Workflow Group Forwarded',
            'details' => ['review_order' => 1],
        ]);
    }

    /* ------------------------------------------------------------------
     | Old addresses
     * ------------------------------------------------------------------ */

    public function test_old_my_tasks_address_redirects_permanently(): void
    {
        $this->actingAs($this->staff)
            ->get('/my-tasks')
            ->assertStatus(301)
            ->assertRedirect(route('my-work.tasks'));

        $this->assertSame(url('/my-work/tasks'), route('my-work.tasks'));
    }

    public function test_old_my_tasks_address_keeps_the_query_string(): void
    {
        $response = $this->actingAs($this->staff)
            ->get('/my-tasks?view=all&status=For%20Revision&page=2')
            ->assertStatus(301);

        $location = $response->headers->get('Location');

        $this->assertStringStartsWith(route('my-work.tasks').'?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame(['page' => '2', 'status' => 'For Revision', 'view' => 'all'], $query);

        // Following it lands on the filtered list.
        $this->actingAs($this->staff)
            ->get($location)
            ->assertOk()
            ->assertViewHas('view', 'all')
            ->assertViewHas('status', 'For Revision');
    }

    public function test_old_my_reviews_address_redirects_permanently_with_the_query_string(): void
    {
        $this->actingAs($this->supervisor)
            ->get('/my-reviews')
            ->assertStatus(301)
            ->assertRedirect(route('my-work.reviews'));

        $this->actingAs($this->supervisor)
            ->get('/my-reviews?from=notification')
            ->assertStatus(301)
            ->assertRedirect(route('my-work.reviews').'?from=notification');
    }

    public function test_old_addresses_still_require_sign_in(): void
    {
        $this->get('/my-tasks?view=overdue')->assertRedirect(route('login'));
        $this->get('/my-reviews')->assertRedirect(route('login'));
        $this->get(route('my-work.tasks'))->assertRedirect(route('login'));
        $this->get(route('my-work.reviews'))->assertRedirect(route('login'));
    }

    /* ------------------------------------------------------------------
     | Tab strip
     * ------------------------------------------------------------------ */

    public function test_assigned_to_me_tab_is_current_on_the_task_list(): void
    {
        $html = $this->actingAs($this->staff)
            ->get(route('my-work.tasks'))
            ->assertOk()
            ->assertSee('<title>Assigned to me', false)
            ->getContent();

        $tabs = $this->tabStrip($html);

        $this->assertStringContainsString('aria-label="My Work"', $tabs);
        $this->assertStringContainsString('href="'.route('my-work.index').'"', $tabs);
        $this->assertMatchesRegularExpression('/href="'.preg_quote(route('my-work.tasks'), '/').'"\s+class="mw-hub-tab is-current"\s+aria-current="page"/', $tabs);
        $this->assertStringContainsString('title="Tasks assigned to you (formerly My Tasks)"', $tabs);
        // Nothing to review: no empty review tab.
        $this->assertStringNotContainsString(route('my-work.reviews'), $tabs);

        // The sidebar marks My Work, not All tasks.
        $this->assertMatchesRegularExpression('/href="'.preg_quote(route('my-work.index'), '/').'"\s+class="nav-link active"/', $html);
        $this->assertDoesNotMatchRegularExpression('/href="'.preg_quote(route('tasks.index'), '/').'"\s+class="nav-link active"/', $html);
    }

    public function test_review_tab_shows_with_its_count_for_a_reviewer(): void
    {
        $this->forwardReviewTo($this->supervisor);

        $html = $this->actingAs($this->supervisor)
            ->get(route('my-work.reviews'))
            ->assertOk()
            ->assertSee('<title>Waiting for my review', false)
            ->getContent();

        $tabs = $this->tabStrip($html);

        $this->assertMatchesRegularExpression('/href="'.preg_quote(route('my-work.reviews'), '/').'"\s+class="mw-hub-tab is-current"\s+aria-current="page"/', $tabs);
        $this->assertStringContainsString('<span class="count-badge count-badge--warning">1<span class="visually-hidden"> pending review</span></span>', $tabs);
        $this->assertStringContainsString('href="'.route('my-work.tasks').'"', $tabs);

        // The My list tab is on My Work itself.
        $listTabs = $this->tabStrip($this->actingAs($this->supervisor)->get(route('my-work.index'))->assertOk()->getContent());
        $this->assertMatchesRegularExpression('/href="'.preg_quote(route('my-work.index'), '/').'"\s+class="mw-hub-tab is-current"\s+aria-current="page"/', $listTabs);
        $this->assertStringContainsString('href="'.route('my-work.reviews').'"', $listTabs);
    }

    // Staff are served My Work at /dashboard, tab strip included.
    public function test_staff_dashboard_is_my_work_with_the_tab_strip(): void
    {
        $tabs = $this->tabStrip($this->actingAs($this->staff)->get(route('dashboard'))->assertOk()->getContent());

        $this->assertStringContainsString('aria-current="page"', $tabs);
        $this->assertStringContainsString('href="'.route('my-work.tasks').'"', $tabs);
    }

    public function test_user_with_only_a_private_list_gets_no_tab_strip(): void
    {
        // A user without a role has only the personal list, so there is nothing to switch to.
        $nobody = User::factory()->create(['name' => 'No Role Yet']);

        $html = $this->actingAs($nobody)->get(route('my-work.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('mw-hub-tabs', $html);
        $this->assertStringNotContainsString(route('my-work.tasks'), $html);
        $this->assertStringNotContainsString(route('my-work.reviews'), $html);
    }

    public function test_my_work_badge_adds_returned_tasks_and_pending_reviews(): void
    {
        // One task returned to the Supervisor for revision plus one review waiting for them.
        $forRevision = DB::table('task_statuses')->where('name', 'For Revision')->value('id');
        $returned = $this->makeTask($this->papRod, $this->supervisor, 'In Progress', now()->addDays(4));
        $returned->update(['status_id' => $forRevision]);
        $this->forwardReviewTo($this->supervisor);

        $html = $this->actingAs($this->supervisor)->get(route('notifications.index'))->assertOk()->getContent();

        $this->assertStringContainsString('<span class="count-badge count-badge--danger nav-badge">2<span class="visually-hidden"> to act on: 1 returned for revision, 1 pending review</span></span>', $html);
    }
}
