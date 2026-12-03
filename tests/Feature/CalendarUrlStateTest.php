<?php

namespace Tests\Feature;

/**
 * The calendar keeps its view and date in the URL (?view=&date=) so Back,
 * refresh and shared links reopen the same month or week, and task events
 * carry the calendar origin for the task page's Back link.
 *
 * Fixtures (ReportTestCase): the Division Head and the staff user with the
 * overdue task under PAP-T-001.
 */
class CalendarUrlStateTest extends ReportTestCase
{
    public function test_view_and_date_from_the_query_seed_the_calendar(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('calendar.index', ['view' => 'timeGridWeek', 'date' => '2026-03-09']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('initialView: "timeGridWeek"', $html);
        $this->assertStringContainsString('var initialDate = "2026-03-09";', $html);
        $this->assertStringContainsString('history.replaceState', $html);
        $this->assertStringContainsString("searchParams.set('view'", $html);
        $this->assertStringContainsString("searchParams.set('date'", $html);
    }

    public function test_unknown_view_and_bad_dates_fall_back_to_this_month(): void
    {
        foreach ([
            ['view' => 'resourceTimeline', 'date' => '2026-02-30'],
            ['view' => '<script>', 'date' => 'next week'],
        ] as $query) {
            $html = $this->actingAs($this->divisionHead)
                ->get(route('calendar.index', $query))
                ->assertOk()
                ->getContent();

            $this->assertStringContainsString('initialView: "dayGridMonth"', $html);
            $this->assertStringContainsString('var initialDate = null;', $html);
        }

        // Array-valued params must not cause an error.
        $this->actingAs($this->divisionHead)
            ->get(route('calendar.index').'?view[]=x&date[]=y')
            ->assertOk();
    }

    // The shared <x-page-header> is used, without the old section label ("eyebrow") above the title.
    public function test_page_uses_the_page_header_without_an_eyebrow(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('Show tasks')
            ->assertDontSee('PROGRAM IMPLEMENTATION')
            ->assertSee('class="x-page-header"', false);
    }

    public function test_task_events_link_with_the_calendar_origin(): void
    {
        $events = $this->actingAs($this->staff)
            ->getJson(route('calendar.events', ['start' => now()->subMonths(2)->toDateString(), 'end' => now()->addMonth()->toDateString()]))
            ->assertOk()
            ->json();

        $task = collect($events)->firstWhere('id', 'task-'.$this->overdueTask->id);
        $this->assertNotNull($task);
        $this->assertSame(route('tasks.show', ['task' => $this->overdueTask, 'from' => 'calendar']), $task['url']);
    }

    public function test_page_has_no_inline_styles_and_a_distinct_header_title(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('calendar.index'))
            ->assertOk()
            ->assertSee('Activities and tasks by date')
            ->getContent();

        $this->assertStringNotContainsString('<style>', $html);
        $this->assertStringNotContainsString('#8a6a1f', $html);
        // The calendar frame lives in components.css: no other module's stylesheet.
        $this->assertStringNotContainsString('css/activities-ui.css', $html);
        $this->assertStringContainsString('.calendar-page {', file_get_contents(public_path('css/components.css')));
    }
}
