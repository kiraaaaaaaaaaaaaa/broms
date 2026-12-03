<?php

namespace Tests\Feature;

use App\Http\Controllers\SearchController;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Global search (GET /search, search.index).
 *
 * Fixtures: ReportTestCase. Staff Jamal Usman (ROD, Assessment Section)
 * holds the two PAP-T-001 tasks; Omar Legal (LD) holds the PAP-T-002 task.
 */
class GlobalSearchTest extends ReportTestCase
{
    /**
     * The fixture task under PAP-T-002 (Legal Division), out of scope for
     * the ROD users.
     */
    private function legalTask(): Task
    {
        return Task::where('pap_id', $this->papLd->id)->firstOrFail();
    }

    /**
     * Inserts a received incoming document owned and held by ROD and returns
     * its id; $attributes override the defaults.
     */
    private function insertDocument(array $attributes): int
    {
        return DB::table('documents')->insertGetId(array_merge([
            'title' => 'Letter',
            'subject' => 'Letter',
            'classification' => 'Incoming',
            'tracking_status' => 'Received',
            'status_changed_at' => now(),
            'holder_type' => 'division',
            'holder_office_id' => $this->ids['ros'],
            'holder_division_id' => $this->ids['rod'],
            'owner_office_id' => $this->ids['ros'],
            'owner_division_id' => $this->ids['rod'],
            'uploaded_by' => $this->staff->id,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    /**
     * Same as insertDocument(), but owned and held by the Legal Division and
     * uploaded by Omar Legal, so ROD users cannot see it.
     */
    private function insertLegalDocument(array $attributes): int
    {
        return $this->insertDocument(array_merge([
            'holder_office_id' => $this->ids['odg'],
            'holder_division_id' => $this->ids['ld'],
            'owner_office_id' => $this->ids['odg'],
            'owner_division_id' => $this->ids['ld'],
            'uploaded_by' => $this->legalStaff->id,
        ], $attributes));
    }

    /* ------------------------------------------------------------------
     | Exact control numbers
     * ------------------------------------------------------------------ */

    public function test_exact_task_control_number_redirects_to_the_task(): void
    {
        $task = $this->overdueTask;

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => $task->controlNumber()]))
            ->assertRedirect(route('tasks.show', $task));

        // Lower case and without the zero padding still match.
        $loose = sprintf('tsk-%d-%d', $task->created_at->year, $task->id);

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => $loose]))
            ->assertRedirect(route('tasks.show', $task));
    }

    public function test_task_control_number_the_user_cannot_open_falls_through_to_results(): void
    {
        $legal = $this->legalTask();

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => $legal->controlNumber()]))
            ->assertOk()
            ->assertDontSee($legal->title)
            ->assertSee('No matches for');
    }

    public function test_exact_document_code_redirects_when_visible(): void
    {
        $mine = $this->insertDocument(['document_code' => 'I-2026-11-0001', 'subject' => 'Request for tax mapping data']);
        $this->insertLegalDocument(['document_code' => 'O-2026-11-0002', 'classification' => 'Outgoing', 'subject' => 'Legal opinion']);

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'i-2026-11-0001']))
            ->assertRedirect(route('documents.show', $mine));

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'O-2026-11-0002']))
            ->assertOk()
            ->assertDontSee('Legal opinion');
    }

    public function test_exact_pap_code_redirects_within_scope(): void
    {
        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'pap-t-001']))
            ->assertRedirect(route('paps.show', $this->papRod));

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'PAP-T-002']))
            ->assertOk()
            ->assertDontSee('Revenue Code IRR Review');

        // The Legal Division Head is redirected to PAP-T-002.
        $this->actingAs($this->otherDivisionHead)
            ->get(route('search.index', ['q' => 'PAP-T-002']))
            ->assertRedirect(route('paps.show', $this->papLd));
    }

    /* ------------------------------------------------------------------
     | Grouped, scoped results
     * ------------------------------------------------------------------ */

    public function test_staff_results_exclude_another_divisions_tasks_and_documents(): void
    {
        $legal = $this->legalTask();
        $this->insertDocument(['document_code' => 'I-2026-11-0003', 'subject' => 'Output for mapping, routing note']);
        $this->insertLegalDocument(['document_code' => 'I-2026-11-0004', 'subject' => 'Output for legal review, confidential']);

        $response = $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'Output for']))
            ->assertOk()
            ->assertSee('id="search-tasks"', false)
            ->assertSee('id="search-documents"', false)
            ->assertSee($this->overdueTask->title)
            ->assertSee($this->completedTask->title)
            ->assertSee('href="' . route('tasks.show', $this->overdueTask) . '"', false)
            ->assertSee($this->overdueTask->controlNumber())
            ->assertSee('Output for mapping, routing note')
            ->assertDontSee($legal->title)
            ->assertDontSee('Output for legal review, confidential')
            // Not an administrator: no Users group.
            ->assertDontSee('id="search-users"', false);

        // "See all" links follow the link contract.
        $response->assertSee('href="' . e(route('tasks.index', ['search' => 'Output for'])) . '"', false)
            ->assertSee('href="' . e(route('documents.index', ['classification' => 'Incoming', 'search' => 'Output for'])) . '"', false)
            ->assertSee('See all 2 tasks');

        // The other division sees its own task and not ours.
        $this->actingAs($this->legalStaff)
            ->get(route('search.index', ['q' => 'Output for']))
            ->assertOk()
            ->assertSee($legal->title)
            ->assertDontSee($this->overdueTask->title)
            ->assertDontSee('Output for mapping, routing note');
    }

    public function test_paps_and_activities_are_scoped(): void
    {
        // Staff find the activity under their own PAP but not the LD PAP, which the admin does find.
        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'Tax']))
            ->assertOk()
            ->assertSee('id="search-activities"', false)
            ->assertSee('Tax Caravan Cotabato')
            ->assertSee('href="' . route('activities.show', \App\Models\PapActivity::first()) . '"', false);

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'Revenue Code']))
            ->assertOk()
            ->assertDontSee('id="search-paps"', false);

        $this->actingAs($this->admin)
            ->get(route('search.index', ['q' => 'Revenue Code']))
            ->assertOk()
            ->assertSee('id="search-paps"', false)
            ->assertSee('href="' . route('paps.show', $this->papLd) . '"', false);
    }

    public function test_users_group_is_for_administrators_only(): void
    {
        $this->actingAs($this->admin)
            ->get(route('search.index', ['q' => 'Jamal']))
            ->assertOk()
            ->assertSee('id="search-users"', false)
            ->assertSee('Jamal Usman')
            ->assertSee('href="' . e(route('users.index', ['search' => $this->staff->email])) . '"', false);

        $this->actingAs($this->divisionHead)
            ->get(route('search.index', ['q' => 'Jamal']))
            ->assertOk()
            ->assertDontSee('id="search-users"', false);
    }

    public function test_short_and_empty_queries_do_not_search(): void
    {
        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => 'O']))
            ->assertOk()
            ->assertSee('Enter at least 2 characters')
            ->assertDontSee('id="search-tasks"', false);

        $this->actingAs($this->staff)
            ->get(route('search.index'))
            ->assertOk()
            ->assertSee('Enter something to search for');
    }

    public function test_array_query_parameter_is_treated_as_empty(): void
    {
        // A crafted ?q[]=tax must not reach a string cast (controller or layout).
        $this->actingAs($this->staff)
            ->get('/search?q[]=tax')
            ->assertOk()
            ->assertSee('Enter something to search for')
            ->assertSee('id="globalSearch"', false);
    }

    public function test_like_wildcards_are_matched_literally(): void
    {
        // "!" is the LIKE escape character, so %, _ and ! itself are prefixed with it.
        $this->assertSame('50!%!_!!', SearchController::escapeLike('50%_!'));

        // Unescaped, "%%" would match every task title.
        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => '%%']))
            ->assertOk()
            ->assertSee('No matches for')
            ->assertDontSee($this->overdueTask->title);

        $this->overdueTask->update(['title' => 'Collect 100% of business tax_returns']);

        $this->actingAs($this->staff)
            ->get(route('search.index', ['q' => '100% of']))
            ->assertOk()
            ->assertSee('Collect 100% of business tax_returns');
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('search.index', ['q' => 'tax']))->assertRedirect(route('login'));
    }
}
