<?php

namespace Tests\Feature;

use App\Models\PapActivity;

/**
 * Track A: PAP activities are scoped by the parent PAP's division / sector.
 * Fixtures (ReportTestCase): PAP-T-001 in ROD (ROS sector) with the
 * activity "Tax Caravan Cotabato" and 2 tasks; PAP-T-002 in LD (ODG sector).
 */
class ActivityScopingTest extends ReportTestCase
{
    protected PapActivity $rodActivity;
    protected PapActivity $ldActivity;

    /**
     * Loads the ROD fixture activity and adds an upcoming LD activity under
     * PAP-T-002 so each division has one activity the other cannot see.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->rodActivity = PapActivity::where('title', 'Tax Caravan Cotabato')->firstOrFail();
        $this->ldActivity = PapActivity::create([
            'pap_id' => $this->papLd->id,
            'title' => 'IRR public consultation, Marawi',
            'location' => 'Marawi City',
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(4)->toDateString(),
            'status' => 'Planned',
        ]);
    }

    /**
     * A valid store/update request body for an activity under PAP-T-001;
     * $overrides replace individual fields.
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'pap_id' => $this->papRod->id,
            'title' => 'Tax Caravan Cotabato',
            'location' => 'Cotabato City',
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => now()->addDays(5)->toDateString(),
            'quarter' => '4',
            'status' => 'Ongoing',
        ], $overrides);
    }

    public function test_index_lists_only_activities_in_scope(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('activities.index'))
            ->assertOk()
            ->assertSee('Tax Caravan Cotabato')
            ->assertDontSee('IRR public consultation, Marawi')
            ->assertSee('Revenue Operations Division (division)');

        $this->actingAs($this->otherDivisionHead)
            ->get(route('activities.index'))
            ->assertOk()
            ->assertSee('IRR public consultation, Marawi')
            ->assertDontSee('Tax Caravan Cotabato');

        $this->actingAs($this->admin)
            ->get(route('activities.index'))
            ->assertOk()
            ->assertSee('Tax Caravan Cotabato')
            ->assertSee('IRR public consultation, Marawi');
    }

    public function test_division_head_of_another_division_gets_403_on_show_edit_and_update(): void
    {
        $this->actingAs($this->otherDivisionHead)
            ->get(route('activities.show', $this->rodActivity))
            ->assertForbidden();

        $this->actingAs($this->otherDivisionHead)
            ->get(route('activities.edit', $this->rodActivity))
            ->assertForbidden();

        $this->actingAs($this->otherDivisionHead)
            ->put(route('activities.update', $this->rodActivity), $this->payload(['title' => 'Hijacked']))
            ->assertForbidden();

        $this->assertSame('Tax Caravan Cotabato', $this->rodActivity->fresh()->title);

        // The owning Division Head still gets the page with its Edit action.
        $this->actingAs($this->divisionHead)
            ->get(route('activities.show', $this->rodActivity))
            ->assertOk()
            ->assertSee('Edit activity');
    }

    public function test_sector_head_sees_sector_and_staff_see_activities_of_their_paps(): void
    {
        $this->actingAs($this->sectorHead)->get(route('activities.show', $this->rodActivity))->assertOk();
        $this->actingAs($this->sectorHead)->get(route('activities.show', $this->ldActivity))->assertForbidden();

        // Staff hold tasks under PAP-T-001, so they may view its activities,
        // but they hold no activities.update permission.
        $this->actingAs($this->staff)
            ->get(route('activities.show', $this->rodActivity))
            ->assertOk()
            ->assertDontSee('Edit activity');
        $this->actingAs($this->staff)->get(route('activities.edit', $this->rodActivity))->assertForbidden();
        $this->actingAs($this->legalStaff)->get(route('activities.show', $this->rodActivity))->assertForbidden();
    }

    public function test_store_and_update_only_accept_pap_of_own_division(): void
    {
        $this->actingAs($this->divisionHead)
            ->post(route('activities.store'), $this->payload(['pap_id' => $this->papLd->id, 'title' => 'Wrong division']))
            ->assertSessionHasErrors('pap_id');
        $this->assertDatabaseMissing('pap_activities', ['title' => 'Wrong division']);

        $this->actingAs($this->divisionHead)
            ->post(route('activities.store'), $this->payload(['title' => 'Taxpayer assistance desk, Cotabato']))
            ->assertRedirect();
        $this->assertDatabaseHas('pap_activities', [
            'title' => 'Taxpayer assistance desk, Cotabato',
            'pap_id' => $this->papRod->id,
            'created_by' => $this->divisionHead->id,
        ]);

        // Cannot move an own activity to another division's PAP.
        $this->actingAs($this->divisionHead)
            ->put(route('activities.update', $this->rodActivity), $this->payload(['pap_id' => $this->papLd->id]))
            ->assertSessionHasErrors('pap_id');

        $this->actingAs($this->divisionHead)
            ->put(route('activities.update', $this->rodActivity), $this->payload(['title' => 'Tax Caravan, Cotabato City']))
            ->assertRedirect(route('activities.show', $this->rodActivity));
        $this->assertSame('Tax Caravan, Cotabato City', $this->rodActivity->fresh()->title);

        // The create form lists only manageable PAPs.
        $this->actingAs($this->divisionHead)
            ->get(route('activities.create'))
            ->assertOk()
            ->assertSee('PAP-T-001')
            ->assertDontSee('PAP-T-002');

        // Staff hold no activities.create.
        $this->actingAs($this->staff)->get(route('activities.create'))->assertForbidden();
    }

    public function test_delete_is_blocked_while_the_activity_has_tasks(): void
    {
        $this->assertSame(2, $this->rodActivity->tasks()->count());

        $this->actingAs($this->divisionHead)
            ->delete(route('activities.destroy', $this->rodActivity))
            ->assertRedirect(route('activities.show', $this->rodActivity))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'it has 2 tasks'));

        $this->assertNotSoftDeleted('pap_activities', ['id' => $this->rodActivity->id]);

        $this->actingAs($this->divisionHead)
            ->get(route('activities.show', $this->rodActivity))
            ->assertSee('cannot be deleted: it has 2 tasks');
    }

    public function test_delete_requires_permission_and_scope_then_soft_deletes(): void
    {
        $empty = PapActivity::create([
            'pap_id' => $this->papRod->id,
            'title' => 'RPT billing orientation',
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'status' => 'Planned',
        ]);

        // Supervisors and Staff hold no activities.delete.
        $this->actingAs($this->supervisor)->delete(route('activities.destroy', $empty))->assertForbidden();
        $this->actingAs($this->staff)->delete(route('activities.destroy', $empty))->assertForbidden();

        // Division Head of another division: out of scope.
        $this->actingAs($this->otherDivisionHead)->delete(route('activities.destroy', $empty))->assertForbidden();

        $this->assertNotSoftDeleted('pap_activities', ['id' => $empty->id]);

        $this->actingAs($this->divisionHead)
            ->delete(route('activities.destroy', $empty))
            ->assertRedirect(route('activities.index'));

        $this->assertSoftDeleted('pap_activities', ['id' => $empty->id, 'updated_by' => $this->divisionHead->id]);

        $this->actingAs($this->divisionHead)->get(route('activities.show', $empty))->assertNotFound();
    }

    public function test_show_page_breadcrumbs_follow_the_hierarchy_and_use_shared_status_pills(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->from(route('activities.create'))
            ->get(route('activities.show', $this->rodActivity))
            ->assertOk()
            ->getContent();

        // Breadcrumbs go up the hierarchy (PAPs > PAP > activity), not back
        // to the form the user just submitted.
        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('href="' . route('paps.index') . '">PAPs</a>', $html);
        $this->assertStringContainsString('href="' . route('paps.show', $this->papRod) . '">PAP-T-001</a>', $html);
        $this->assertStringNotContainsString('href="' . route('activities.create') . '"', $html);

        // Task statuses use <x-status>, same as task pages and My Work.
        $this->assertStringContainsString('class="x-status x-status--', $html);
        $this->assertStringNotContainsString('activity-show-task-status', $html);
    }

    public function test_pap_hint_names_the_viewers_scope_and_is_hidden_for_admins(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('activities.create'))
            ->assertOk()
            ->assertSee('Only PAPs of Revenue Operations Division (division) are listed.')
            ->assertDontSee('Sector Heads: your sector');

        $this->actingAs($this->admin)
            ->get(route('activities.create'))
            ->assertOk()
            ->assertDontSee('Only PAPs of', false);

        $this->actingAs($this->divisionHead)
            ->get(route('activities.edit', $this->rodActivity))
            ->assertOk()
            ->assertSee('Only PAPs of Revenue Operations Division (division) are listed.');

        $this->actingAs($this->divisionHead)
            ->post(route('activities.store'), $this->payload(['pap_id' => $this->papLd->id, 'title' => 'Wrong division']))
            ->assertSessionHasErrors(['pap_id' => 'Choose a PAP of Revenue Operations Division (division).']);
    }

    public function test_an_activity_with_tasks_cannot_move_to_another_pap(): void
    {
        // A second PAP in the same division, so the move passes the scope check.
        $otherRodPap = $this->makePap('PAP-T-003', 'RPT Delinquency Drive', $this->papRod->division_id, $this->supervisor);

        $this->actingAs($this->divisionHead)
            ->from(route('activities.edit', $this->rodActivity))
            ->put(route('activities.update', $this->rodActivity), $this->payload(['pap_id' => $otherRodPap->id, 'title' => 'Moved caravan']))
            ->assertRedirect(route('activities.edit', $this->rodActivity))
            ->assertSessionHasErrors(['pap_id' => 'This activity has 2 tasks under PAP-T-001, so it has to stay under that PAP. To run it under another PAP, create a new activity there and move or recreate the tasks.']);

        $fresh = $this->rodActivity->fresh();
        $this->assertSame($this->papRod->id, (int) $fresh->pap_id);
        $this->assertSame('Tax Caravan Cotabato', $fresh->title);

        // Admins are held to the same rule.
        $this->actingAs($this->admin)
            ->put(route('activities.update', $this->rodActivity), $this->payload(['pap_id' => $otherRodPap->id]))
            ->assertSessionHasErrors('pap_id');

        // Without tasks the activity may move.
        $this->actingAs($this->divisionHead)
            ->post(route('activities.store'), $this->payload(['title' => 'Business permit desk, Datu Odin Sinsuat']))
            ->assertRedirect();
        $empty = PapActivity::where('title', 'Business permit desk, Datu Odin Sinsuat')->firstOrFail();

        $this->actingAs($this->divisionHead)
            ->put(route('activities.update', $empty), $this->payload(['pap_id' => $otherRodPap->id, 'title' => 'Business permit desk, Datu Odin Sinsuat']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('activities.show', $empty));
        $this->assertSame($otherRodPap->id, (int) $empty->fresh()->pap_id);
    }
}
