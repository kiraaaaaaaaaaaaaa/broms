<?php

namespace Tests\Feature;

use App\Models\PapActivity;
use App\Models\Role;
use Illuminate\Support\Facades\DB;

/**
 * Activity detail, add and edit pages: hierarchy breadcrumbs, the upward
 * link to the PAP, "Create task for this activity", linked documents and
 * keeping the PAP context through create / cancel.
 *
 * Fixtures (ReportTestCase): the ROD activity "Tax Caravan Cotabato" under
 * PAP-T-001 with the overdue and completed tasks; PAP-T-002 belongs to LD.
 */
class ActivityPageTest extends ReportTestCase
{
    protected PapActivity $activity;

    /**
     * Loads the fixture activity "Tax Caravan Cotabato" (PAP-T-001, ROD).
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->activity = PapActivity::where('title', 'Tax Caravan Cotabato')->firstOrFail();
    }

    /**
     * Inserts a ROD-held incoming document directly into the table and
     * returns its id; $attributes override the defaults.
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

    public function test_show_links_up_to_the_pap_and_offers_create_task_with_context(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.show', $this->activity))
            ->assertOk()
            ->assertSee('Create task for this activity')
            ->getContent();

        $createUrl = route('tasks.create', ['pap_id' => $this->papRod->id, 'activity_id' => $this->activity->id, 'from' => 'activity:' . $this->activity->id]);
        $this->assertStringContainsString('href="' . e($createUrl) . '"', $html);

        // Upward links: breadcrumb and the Details panel.
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'href="' . route('paps.show', $this->papRod) . '"'));

        // Task rows link through the title with the origin, no "View task" buttons.
        $taskUrl = route('tasks.show', ['task' => $this->overdueTask, 'from' => 'activity:' . $this->activity->id]);
        $this->assertStringContainsString('<a href="' . e($taskUrl) . '">' . e($this->overdueTask->title) . '</a>', $html);
        $this->assertStringNotContainsString('View task', $html);
        $this->assertStringNotContainsString('PROGRAM IMPLEMENTATION', $html);
    }

    public function test_create_task_link_needs_tasks_create_and_pap_link_needs_paps_view(): void
    {
        // A custom role holding only activities.view, made focal of the activity so it can open it.
        $role = Role::create(['name' => 'Activity Viewer', 'description' => 'activities.view only']);
        $role->permissions()->attach(DB::table('permissions')->where('name', 'activities.view')->value('id'));
        $viewer = $this->makeUser('Activity Viewer', $this->ids['ros'], $this->ids['rod'], null, 'Vic Viewer');
        $this->activity->update(['focal_user_id' => $viewer->id]);

        $html = $this->actingAs($viewer)
            ->get(route('activities.show', $this->activity))
            ->assertOk()
            ->assertDontSee('Create task for this activity')
            ->getContent();

        $this->assertStringNotContainsString('href="' . route('paps.show', $this->papRod) . '"', $html);
        $this->assertStringContainsString('href="' . route('activities.index') . '">Activities</a>', $html);
    }

    public function test_linked_documents_panel_lists_only_documents_the_viewer_can_open(): void
    {
        // Both documents are linked to a task of the activity; only the ROD one is in the viewer's scope.
        $visible = $this->insertDocument(['document_code' => 'I-2026-11-0101', 'subject' => 'Caravan venue request']);
        $hidden = $this->insertDocument([
            'document_code' => 'I-2026-11-0102',
            'subject' => 'Legal hold memo',
            'holder_office_id' => $this->ids['odg'],
            'holder_division_id' => $this->ids['ld'],
            'owner_office_id' => $this->ids['odg'],
            'owner_division_id' => $this->ids['ld'],
            'uploaded_by' => $this->legalStaff->id,
        ]);

        foreach ([$visible, $hidden] as $documentId) {
            DB::table('document_links')->insert(['document_id' => $documentId, 'related_type' => 'task', 'related_id' => $this->overdueTask->id, 'created_at' => now()]);
        }

        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.show', $this->activity))
            ->assertOk()
            ->assertSee('Linked documents')
            ->assertSee('Caravan venue request')
            ->assertDontSee('Legal hold memo')
            ->getContent();

        $this->assertStringContainsString('href="' . route('documents.show', $visible) . '"', $html);
        $this->assertStringContainsString($this->overdueTask->controlNumber(), $html);
    }

    public function test_create_keeps_the_pap_context_and_never_uses_the_previous_url(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->from(route('dashboard'))
            ->get(route('activities.create', ['pap_id' => $this->papRod->id]))
            ->assertOk()
            ->getContent();

        // Cancel and the breadcrumb lead back to the PAP; the PAP is preselected.
        $this->assertStringContainsString('<a href="' . route('paps.show', $this->papRod) . '" class="btn btn--secondary">Cancel</a>', $html);
        $this->assertMatchesRegularExpression('/<option value="' . $this->papRod->id . '"\s+selected>/', $html);
        $this->assertStringNotContainsString('href="' . route('dashboard') . '" class="btn', $html);
        $this->assertStringContainsString('<span class="req" aria-hidden="true">*</span>', $html);

        // A PAP the user does not manage is ignored: back to the list.
        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.create', ['pap_id' => $this->papLd->id]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('<a href="' . route('activities.index') . '" class="btn btn--secondary">Cancel</a>', $html);
        $this->assertStringNotContainsString('PAP-T-002', $html);
    }

    // A failed update redirects back and the field shows its own inline error.
    public function test_edit_breadcrumbs_and_inline_errors(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.edit', $this->activity))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('href="' . route('paps.show', $this->papRod) . '">PAP-T-001</a>', $html);
        $this->assertStringContainsString('href="' . route('activities.show', $this->activity) . '">Tax Caravan Cotabato</a>', $html);
        $this->assertStringContainsString('<span aria-current="page">Edit</span>', $html);

        $this->actingAs($this->divisionHead)
            ->from(route('activities.edit', $this->activity))
            ->put(route('activities.update', $this->activity), ['pap_id' => $this->papRod->id, 'title' => '', 'status' => 'Ongoing'])
            ->assertRedirect(route('activities.edit', $this->activity));

        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.edit', $this->activity))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="activity-title-error"', $html);
        $this->assertMatchesRegularExpression('/id="activity-title"[^>]*aria-invalid="true"/s', $html);
        // The layout summary is off: the error is not listed twice.
        $this->assertStringNotContainsString('x-flash__list', $html);
    }

    // Uses a fresh activity without tasks, since delete is only offered when nothing hangs off it.
    public function test_delete_uses_the_in_page_confirm_without_native_dialogs(): void
    {
        $empty = PapActivity::create(['pap_id' => $this->papRod->id, 'title' => 'RPT billing orientation', 'status' => 'Planned']);

        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.show', $empty))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-x-confirm', $html);
        $this->assertStringContainsString('action="' . route('activities.destroy', $empty) . '"', $html);
        $this->assertStringNotContainsString('return confirm(', $html);
        $this->assertStringNotContainsString('window.confirm', $html);
    }

    public function test_edit_form_keeps_the_stored_quarter_selected(): void
    {
        $this->activity->update(['quarter' => 2]);

        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.edit', $this->activity))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<option value="2"\s+selected>/', $html);

        // Old input sent back as "Q3" after a failed save also selects Q3.
        $html = $this->actingAs($this->divisionHead)
            ->withSession(['_old_input' => ['quarter' => 'Q3']])
            ->get(route('activities.edit', $this->activity))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/<option value="3"\s+selected>/', $html);
    }

    public function test_linked_document_task_links_carry_the_activity_origin(): void
    {
        $documentId = $this->insertDocument(['document_code' => 'I-2026-11-0111', 'subject' => 'Caravan logistics']);
        DB::table('document_links')->insert(['document_id' => $documentId, 'related_type' => 'task', 'related_id' => $this->overdueTask->id, 'created_at' => now()]);

        $html = $this->actingAs($this->divisionHead)
            ->get(route('activities.show', $this->activity))
            ->assertOk()
            ->getContent();

        $url = route('tasks.show', ['task' => $this->overdueTask->id, 'from' => 'activity:' . $this->activity->id]);
        $this->assertStringContainsString('<a href="' . e($url) . '" class="x-control-no__value">', $html);
    }

    // The index shows its short subtitle, not the older long description.
    public function test_index_header_does_not_repeat_the_topbar_title(): void
    {
        $this->actingAs($this->divisionHead)
            ->get(route('activities.index'))
            ->assertOk()
            ->assertSee('Activities you can see')
            ->assertDontSee('Activities under the PAPs you can see, with their schedule');
    }
}
