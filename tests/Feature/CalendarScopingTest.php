<?php

namespace Tests\Feature;

use App\Models\PapActivity;
use App\Models\Task;

/**
 * Track A: /calendar/events only returns activities and tasks the viewer
 * can open, and the page initializes FullCalendar once.
 *
 * Fixtures (ReportTestCase): ROD activity "Tax Caravan Cotabato" with two
 * staff tasks under PAP-T-001, and one LD task under PAP-T-002.
 */
class CalendarScopingTest extends ReportTestCase
{
    /**
     * Requests the calendar JSON feed as $user for 60 days either side of
     * today (extra $query params merged in) and returns the event ids, which
     * are prefixed "activity-", "task-" or "office-".
     */
    private function eventIds($user, array $query = []): array
    {
        $range = [
            'start' => now()->subDays(60)->toDateString(),
            'end' => now()->addDays(60)->toDateString(),
        ];

        return collect(
            $this->actingAs($user)
                ->getJson(route('calendar.events', array_merge($range, $query)))
                ->assertOk()
                ->json()
        )->pluck('id')->all();
    }

    public function test_division_head_of_another_division_does_not_see_its_activities_or_tasks(): void
    {
        $rodActivity = PapActivity::where('title', 'Tax Caravan Cotabato')->firstOrFail();
        $rodTaskIds = Task::where('pap_id', $this->papRod->id)->pluck('id');
        $ldTaskId = Task::where('pap_id', $this->papLd->id)->value('id');

        $other = $this->eventIds($this->otherDivisionHead);

        $this->assertNotContains('activity-' . $rodActivity->id, $other);
        foreach ($rodTaskIds as $id) {
            $this->assertNotContains('task-' . $id, $other);
        }
        $this->assertContains('task-' . $ldTaskId, $other);

        $own = $this->eventIds($this->divisionHead);

        $this->assertContains('activity-' . $rodActivity->id, $own);
        foreach ($rodTaskIds as $id) {
            $this->assertContains('task-' . $id, $own);
        }
        $this->assertNotContains('task-' . $ldTaskId, $own);
    }

    public function test_staff_see_only_their_own_tasks_and_the_activities_of_their_paps(): void
    {
        $ldTaskId = Task::where('pap_id', $this->papLd->id)->value('id');

        $ids = $this->eventIds($this->staff);

        $this->assertContains('task-' . $this->overdueTask->id, $ids);
        $this->assertNotContains('task-' . $ldTaskId, $ids);

        // A task in the same PAP held by someone else stays hidden.
        $colleague = $this->makeUser('Staff', $this->ids['ros'], $this->ids['rod'], null, 'Sitti Colleague');
        $theirs = $this->makeTask($this->papRod, $colleague, 'In Progress', now()->addDays(3));

        $this->assertNotContains('task-' . $theirs->id, $this->eventIds($this->staff));
    }

    public function test_show_tasks_off_returns_activities_only(): void
    {
        $ids = $this->eventIds($this->admin, ['tasks' => 0]);

        $this->assertNotEmpty($ids);
        foreach ($ids as $id) {
            $this->assertStringStartsWith('activity-', $id);
        }
    }

    public function test_calendar_page_initializes_fullcalendar_once(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('Show tasks')
            ->assertDontSee('Unable to load calendar events', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'new FullCalendar.Calendar('));
    }

    // Task events are painted in the darker gold #8a6a1f chosen for WCAG AA text contrast.
    public function test_task_events_use_the_aa_contrast_gold(): void
    {
        $range = [
            'start' => now()->subDays(60)->toDateString(),
            'end' => now()->addDays(60)->toDateString(),
        ];

        $tasks = collect(
            $this->actingAs($this->admin)
                ->getJson(route('calendar.events', $range))
                ->assertOk()
                ->json()
        )->filter(fn ($e) => str_starts_with($e['id'], 'task-'));

        $this->assertNotEmpty($tasks);
        foreach ($tasks as $event) {
            $this->assertSame('#8a6a1f', $event['backgroundColor']);
        }
    }
}
