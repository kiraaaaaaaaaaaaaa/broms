<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * Live search for searchable dropdowns (LookupController, lookup.*):
 * auth, permission, scope, escaped LIKE, row limit, throttle.
 * Fixtures: ReportTestCase.
 */
class LookupTest extends ReportTestCase
{
    /**
     * The result ids of a lookup JSON response, as sorted integers.
     */
    private function ids($response): array
    {
        return collect($response->json('results'))->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    public function test_guests_cannot_use_lookups(): void
    {
        foreach (['users', 'paps', 'tasks', 'documents', 'offices'] as $name) {
            $this->getJson(route('lookup.'.$name, ['q' => 'a']))->assertUnauthorized();
            $this->get(route('lookup.'.$name))->assertRedirect(route('login'));
        }
    }

    public function test_every_lookup_route_is_throttled(): void
    {
        foreach (['users', 'paps', 'tasks', 'documents', 'offices'] as $name) {
            $middleware = Route::getRoutes()->getByName('lookup.'.$name)->gatherMiddleware();
            $this->assertContains('throttle:60,1', $middleware, $name);
            $this->assertContains('auth', $middleware, $name);
        }
    }

    public function test_users_lookup_needs_a_permission_to_assign_or_manage(): void
    {
        $reviewer = $this->makeUser('Reviewer', $this->ids['ros'], $this->ids['rod'], null, 'Rita Reviewer');
        $noRole = User::factory()->create(['name' => 'Nora Norole']);

        $this->actingAs($reviewer)->getJson(route('lookup.users', ['q' => 'Jamal']))->assertForbidden();
        $this->actingAs($noRole)->getJson(route('lookup.users', ['q' => 'Jamal']))->assertForbidden();

        // Staff can create tasks, so they can pick an assignee.
        $this->actingAs($this->staff)
            ->getJson(route('lookup.users', ['q' => 'Jamal']))
            ->assertOk()
            ->assertJsonPath('results.0.text', 'Jamal Usman')
            ->assertJsonPath('results.0.sub', 'Assessment Section');
    }

    public function test_users_lookup_lists_active_accounts_only_and_matches_email_only_for_account_managers(): void
    {
        $this->legalStaff->update(['is_active' => false]);

        $this->actingAs($this->admin)
            ->getJson(route('lookup.users', ['q' => 'Omar']))
            ->assertOk()
            ->assertJsonCount(0, 'results');

        // An email-only match: admins (user-management.view) find it.
        $this->staff->update(['email' => 'zz-unique-mail@example.test']);

        $this->actingAs($this->admin)
            ->getJson(route('lookup.users', ['q' => 'zz-unique-mail']))
            ->assertJsonPath('results.0.id', $this->staff->id);

        // Supervisor: tasks.create but no user-management.view.
        $this->actingAs($this->supervisor)
            ->getJson(route('lookup.users', ['q' => 'zz-unique-mail']))
            ->assertOk()
            ->assertJsonCount(0, 'results');
    }

    public function test_search_text_is_matched_literally(): void
    {
        User::factory()->create(['name' => 'Percent 50% Person']);
        User::factory()->create(['name' => 'Percent 500 Person']);
        User::factory()->create(['name' => 'Under a_b Score']);
        User::factory()->create(['name' => 'Under axb Score']);

        $this->actingAs($this->admin)
            ->getJson(route('lookup.users', ['q' => '50%']))
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.text', 'Percent 50% Person');

        $this->actingAs($this->admin)
            ->getJson(route('lookup.users', ['q' => 'a_b']))
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.text', 'Under a_b Score');

        // A lone % is a character, not "everything".
        $this->actingAs($this->admin)
            ->getJson(route('lookup.users', ['q' => '%']))
            ->assertJsonCount(1, 'results');
    }

    public function test_results_are_limited_to_twenty(): void
    {
        User::factory()->count(25)->sequence(fn ($s) => ['name' => 'Bulk Person '.str_pad((string) $s->index, 2, '0', STR_PAD_LEFT)])->create();

        $this->actingAs($this->admin)
            ->getJson(route('lookup.users', ['q' => 'Bulk Person']))
            ->assertOk()
            ->assertJsonCount(20, 'results');
    }

    public function test_paps_lookup_follows_the_pap_scope(): void
    {
        $this->actingAs($this->admin)
            ->getJson(route('lookup.paps', ['q' => 'PAP-T']))
            ->assertOk()
            ->assertJsonCount(2, 'results');

        // Division Head of ROD sees only the ROD PAP.
        $response = $this->actingAs($this->divisionHead)->getJson(route('lookup.paps', ['q' => 'PAP-T']))->assertOk();
        $this->assertSame([$this->papRod->id], $this->ids($response));
        $this->assertStringContainsString('Business Tax Mapping', $response->json('results.0.text'));

        // Legal staff ("own" scope) sees neither (not focal, no task under ROD).
        $response = $this->actingAs($this->legalStaff)->getJson(route('lookup.paps', ['q' => 'Business']))->assertOk();
        $this->assertSame([], $this->ids($response));

        $noRole = User::factory()->create();
        $this->actingAs($noRole)->getJson(route('lookup.paps', ['q' => 'PAP']))->assertForbidden();
    }

    public function test_tasks_lookup_lists_only_tasks_the_user_can_open(): void
    {
        // Every fixture task title starts with "Output for"; LD staff get only the PAP-T-002 one.
        $response = $this->actingAs($this->legalStaff)->getJson(route('lookup.tasks', ['q' => 'Output for']))->assertOk();

        $this->assertNotEmpty($this->ids($response));
        foreach ($response->json('results') as $row) {
            $this->assertStringContainsString('PAP-T-002', $row['text']);
        }

        // Control number search.
        $code = $this->overdueTask->controlNumber();
        $this->actingAs($this->staff)
            ->getJson(route('lookup.tasks', ['q' => $code]))
            ->assertJsonPath('results.0.id', $this->overdueTask->id);

        // Not visible to legal staff even by number.
        $this->actingAs($this->legalStaff)
            ->getJson(route('lookup.tasks', ['q' => $code]))
            ->assertJsonCount(0, 'results');
    }

    public function test_documents_lookup_uses_document_visibility(): void
    {
        $document = Document::create([
            'title' => 'Tax mapping memo',
            'subject' => 'Tax mapping memo',
            'classification' => 'Digital',
            'uploaded_by' => $this->staff->id,
            'owner_office_id' => $this->ids['ros'],
            'owner_division_id' => $this->ids['rod'],
            'owner_unit_id' => $this->ids['unit'],
        ]);

        $this->actingAs($this->staff)
            ->getJson(route('lookup.documents', ['q' => 'mapping memo']))
            ->assertOk()
            ->assertJsonPath('results.0.id', $document->id);

        $this->actingAs($this->legalStaff)
            ->getJson(route('lookup.documents', ['q' => 'mapping memo']))
            ->assertOk()
            ->assertJsonCount(0, 'results');

        $noRole = User::factory()->create();
        $this->actingAs($noRole)->getJson(route('lookup.documents', ['q' => 'memo']))->assertForbidden();
    }

    public function test_offices_lookup_lists_active_sectors(): void
    {
        $this->actingAs($this->staff)
            ->getJson(route('lookup.offices', ['q' => 'Revenue']))
            ->assertOk()
            ->assertJsonPath('results.0.text', 'Revenue Operations Sector')
            ->assertJsonPath('results.0.sub', 'ROS');

        // A user with no role is refused.
        $noRole = User::factory()->create();
        $noRole->roles()->detach();
        $this->actingAs($noRole)->getJson(route('lookup.offices', ['q' => 'Revenue']))->assertForbidden();
    }

    /* ------------------------------------------------------------------
     | Document › Linked records: pick a task or PAP by live search
     * ------------------------------------------------------------------ */

    /**
     * A digital document owned by ROD's Assessment Section and uploaded by
     * the ROD staff user.
     */
    private function rodDocument(): Document
    {
        return Document::create([
            'title' => 'Tax mapping memo',
            'subject' => 'Tax mapping memo',
            'classification' => 'Digital',
            'uploaded_by' => $this->staff->id,
            'owner_office_id' => $this->ids['ros'],
            'owner_division_id' => $this->ids['rod'],
            'owner_unit_id' => $this->ids['unit'],
        ]);
    }

    // Norhaya (Supervisor, ROD) may link records to her unit's documents.
    public function test_document_link_form_offers_live_search_pickers(): void
    {
        $document = $this->rodDocument();

        $html = $this->actingAs($this->supervisor)->get(route('documents.show', $document))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select id="l-task" name="task_id" data-remote="'.preg_quote(route('lookup.tasks'), '/').'"/', $html);
        $this->assertMatchesRegularExpression('/<select id="l-pap" name="pap_id" data-remote="'.preg_quote(route('lookup.paps'), '/').'"/', $html);
        $this->assertStringContainsString('<label for="l-task">Link a task</label>', $html);
        $this->assertStringContainsString('<label for="l-pap">Link a PAP</label>', $html);
        // Typing the number still works.
        $this->assertStringContainsString('name="reference"', $html);
    }

    public function test_document_links_a_picked_task_or_pap_only_when_the_user_can_open_it(): void
    {
        $document = $this->rodDocument();
        $legalTask = Task::where('pap_id', $this->papLd->id)->firstOrFail();

        $this->actingAs($this->supervisor)
            ->post(route('documents.links.store', $document), ['task_id' => $this->overdueTask->id])
            ->assertRedirect(route('documents.show', $document).'#links');
        $this->assertDatabaseHas('document_links', ['document_id' => $document->id, 'related_type' => 'task', 'related_id' => $this->overdueTask->id]);

        $this->actingAs($this->supervisor)
            ->post(route('documents.links.store', $document), ['pap_id' => $this->papRod->id])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('document_links', ['document_id' => $document->id, 'related_type' => 'pap', 'related_id' => $this->papRod->id]);

        // Records outside the user's reach are refused.
        $this->actingAs($this->supervisor)
            ->post(route('documents.links.store', $document), ['task_id' => $legalTask->id])
            ->assertSessionHasErrors('task_id');
        $this->actingAs($this->supervisor)
            ->post(route('documents.links.store', $document), ['pap_id' => $this->papLd->id])
            ->assertSessionHasErrors('pap_id');
        $this->actingAs($this->supervisor)
            ->post(route('documents.links.store', $document), ['task_id' => 999999])
            ->assertSessionHasErrors('task_id');

        $this->assertDatabaseCount('document_links', 2);

        // Nothing chosen or typed.
        $this->actingAs($this->supervisor)
            ->post(route('documents.links.store', $document), [])
            ->assertSessionHasErrors('reference');

        // Typing the task number still links it.
        $this->actingAs($this->supervisor)
            ->post(route('documents.links.store', $document), ['reference' => $this->overdueTask->controlNumber()])
            ->assertSessionHasNoErrors();
    }
}
