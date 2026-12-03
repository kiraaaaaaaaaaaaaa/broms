<?php

namespace Tests\Feature;

use App\Models\PapActivity;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Activities list filters (link contract: /activities?search=&pap=&status=&quarter=).
 *
 * Fixtures (ReportTestCase): PAP-T-001 (ROD) has "Tax Caravan Cotabato",
 * started 20 days ago, ends in 5 days, with one Completed task and one
 * In Progress task 5 days past due, so it reads as Delayed.
 */
class ActivityFilterTest extends ReportTestCase
{
    /**
     * Activities created in setUp, keyed by title.
     *
     * @var array<string, PapActivity>
     */
    private array $made = [];

    /**
     * Adds ROD activities so that, together with the base fixture, every
     * monitoring status (Upcoming, Ongoing, Delayed, Completed, Deferred,
     * Cancelled) is represented, plus one LD activity outside ROD's scope.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $make = fn (string $title, array $attributes) => $this->made[$title] = PapActivity::create(array_merge([
            'pap_id' => $this->papRod->id,
            'title' => $title,
            'status' => 'Planned',
        ], $attributes));

        $make('RPT billing orientation', ['start_date' => now()->addDays(10)->toDateString(), 'end_date' => now()->addDays(11)->toDateString(), 'quarter' => '4', 'location' => 'Datu Odin Sinsuat']);
        $make('Taxpayer help desk', ['start_date' => now()->subDays(2)->toDateString(), 'end_date' => now()->addDays(2)->toDateString(), 'quarter' => 'Q3']);
        $make('Mapping debrief', ['start_date' => now()->subDays(9)->toDateString(), 'end_date' => now()->subDays(3)->toDateString()]);
        $make('Closed orientation', ['start_date' => now()->subDays(40)->toDateString(), 'end_date' => now()->subDays(30)->toDateString(), 'status' => 'Completed']);
        $make('Deferred forum', ['start_date' => now()->addDays(3)->toDateString(), 'status' => 'Deferred']);
        $make('Cancelled caravan 100%_off', ['status' => 'Cancelled']);

        // All tasks done and the end date passed: derived Completed.
        $done = $make('Finished survey', ['start_date' => now()->subDays(20)->toDateString(), 'end_date' => now()->subDays(1)->toDateString(), 'status' => 'Ongoing']);
        $this->makeTask($this->papRod, $this->staff, 'Completed', now()->subDays(4), $done->id, now()->subDays(4));

        // Open-ended, all tasks done: derived Completed too.
        $openEnded = $make('Open-ended drive', ['start_date' => now()->subDays(5)->toDateString(), 'status' => 'Ongoing']);
        $this->makeTask($this->papRod, $this->staff, 'Completed', now()->addDays(4), $openEnded->id, now()->subDay());

        // Upcoming, but with an overdue task: Delayed.
        $upcomingLate = $make('Upcoming but late', ['start_date' => now()->addDays(4)->toDateString(), 'end_date' => now()->addDays(6)->toDateString()]);
        $this->makeTask($this->papRod, $this->staff, 'Pending', now()->subDays(1), $upcomingLate->id);

        // An activity of the Legal Division: never in ROD lists.
        PapActivity::create(['pap_id' => $this->papLd->id, 'title' => 'IRR consultation, Marawi', 'status' => 'Planned', 'quarter' => '4']);
    }

    /**
     * Loads the list page as the given user (Division Head by default) and
     * returns, sorted, the titles of every activity (trashed included) whose
     * escaped title appears in the HTML.
     */
    private function titles(string $url, $user = null): array
    {
        $response = $this->actingAs($user ?? $this->divisionHead)->get($url)->assertOk();

        return collect(PapActivity::withTrashed()->pluck('title'))
            ->filter(fn ($title) => str_contains($response->getContent(), e($title)))
            ->sort()
            ->values()
            ->all();
    }

    public function test_status_filter_matches_the_monitoring_status_of_every_activity(): void
    {
        $visible = PapActivity::query()->visibleTo($this->divisionHead)->with('tasks.status')->get();

        foreach (PapActivity::MONITORING_STATUSES as $status) {
            $expected = $visible->filter(fn (PapActivity $a) => $a->monitoringStatus() === $status)->pluck('title')->sort()->values()->all();
            $actual = $this->titles(route('activities.index', ['status' => $status]));

            $this->assertSame($expected, $actual, "Status filter {$status}");
        }

        // Sanity: the fixtures cover every status.
        $this->assertSame(
            collect(PapActivity::MONITORING_STATUSES)->sort()->values()->all(),
            $visible->map->monitoringStatus()->unique()->sort()->values()->all()
        );
    }

    public function test_status_is_case_insensitive_and_unknown_values_are_ignored(): void
    {
        $this->assertSame(['RPT billing orientation'], $this->titles(route('activities.index', ['status' => 'upcoming'])));

        // Unknown status values and array-valued or out-of-range params fall back to the unfiltered list.
        $all = $this->titles(route('activities.index'));
        $this->assertSame($all, $this->titles(route('activities.index', ['status' => 'Bogus'])));
        $this->assertSame($all, $this->titles(route('activities.index').'?status[]=Delayed&pap[]=1&quarter=9&search[]=x'));
    }

    public function test_search_pap_and_quarter_filters_and_scope(): void
    {
        // Search matches title, location and PAP code; LIKE wildcards are literal.
        $this->assertSame(['RPT billing orientation'], $this->titles(route('activities.index', ['search' => 'Odin'])));
        $this->assertSame(['Cancelled caravan 100%_off'], $this->titles(route('activities.index', ['search' => '100%_'])));
        $this->assertCount(PapActivity::where('pap_id', $this->papRod->id)->count(), $this->titles(route('activities.index', ['search' => 'PAP-T-001'])));

        // Quarter accepts 4 and Q3 as stored.
        $this->assertSame(['RPT billing orientation'], $this->titles(route('activities.index', ['quarter' => 4])));
        $this->assertSame(['Taxpayer help desk'], $this->titles(route('activities.index', ['quarter' => 'Q3'])));

        // PAP filter narrows, and never widens the viewer's scope.
        $this->assertSame([], $this->titles(route('activities.index', ['pap' => $this->papLd->id])));
        $this->assertSame(['IRR consultation, Marawi'], $this->titles(route('activities.index', ['pap' => $this->papLd->id]), $this->admin));
        $this->assertNotContains('IRR consultation, Marawi', $this->titles(route('activities.index', ['quarter' => 4])));
    }

    // 16 matching rows force a second page, so pagination links must carry the filters.
    public function test_toolbar_keeps_values_and_pagination_keeps_the_query_string(): void
    {
        foreach (range(1, 16) as $i) {
            PapActivity::create(['pap_id' => $this->papRod->id, 'title' => "Barangay visit {$i}", 'status' => 'Planned', 'quarter' => '2']);
        }

        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.index', ['quarter' => 2, 'search' => 'Barangay']))
            ->assertOk()
            ->assertSeeText('16 activities match')
            ->getContent();

        $this->assertStringContainsString('value="Barangay"', $html);
        $this->assertMatchesRegularExpression('/<option value="2"\s+selected>Q2<\/option>/', $html);
        $this->assertStringContainsString('quarter=2', $html);
        $this->assertStringContainsString('search=Barangay', $html);
        $this->assertStringContainsString('page=2', $html);
        // <x-filter-bar>: Apply, and Reset while something is filtered.
        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn--secondary">.*?Apply<\/button>/s', $html);
        $this->assertStringContainsString('href="'.route('activities.index').'" class="btn btn--ghost"', $html);
    }

    public function test_rows_link_title_and_pap_and_offer_no_lone_view_button(): void
    {
        $html = $this->actingAs($this->divisionHead)->get(route('activities.index'))->assertOk()->getContent();

        $activity = $this->made['Taxpayer help desk'];
        $this->assertStringContainsString('<a href="'.route('activities.show', $activity).'">Taxpayer help desk</a>', $html);
        $this->assertStringContainsString('href="'.route('paps.show', $this->papRod).'" class="mono">PAP-T-001</a>', $html);
        $this->assertStringContainsString('aria-label="Edit Taxpayer help desk"', $html);
        $this->assertStringNotContainsString('>View<', $html);
        $this->assertStringNotContainsString('PROGRAM IMPLEMENTATION', $html);

        // Staff hold no activities.update and see no Edit buttons.
        $this->actingAs($this->staff)
            ->get(route('activities.index'))
            ->assertOk()
            ->assertDontSee('aria-label="Edit Taxpayer help desk"', false);
    }

    public function test_empty_states_offer_the_next_step(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('activities.index', ['search' => 'nothing like this']))
            ->assertOk()
            ->assertSee('No activities match these filters')
            ->assertSee('Reset filters');

        // Soft-delete every activity and unlink tasks to reach the "nothing created yet" state.
        DB::table('pap_activities')->update(['deleted_at' => now()]);
        Task::query()->update(['pap_activity_id' => null]);

        $this->actingAs($this->divisionHead)
            ->get(route('activities.index'))
            ->assertOk()
            ->assertSee('No activities yet')
            ->assertSee('href="'.route('activities.create').'"', false);
    }
}
