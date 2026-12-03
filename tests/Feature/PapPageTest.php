<?php

namespace Tests\Feature;

use App\Models\Pap;
use App\Models\PapActivity;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * PAP list and PAP page navigation: page header, count drill-downs, task
 * creation with the pap origin, linked documents, empty states.
 *
 * Fixtures: ReportTestCase.
 */
class PapPageTest extends ReportTestCase
{
    /**
     * Inserts a Received Incoming document held and owned by ROD, uploaded by
     * staff; $attributes overrides any column. Returns the document id.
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

    public function test_show_header_links_counts_and_task_creation_with_the_pap_origin(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->assertSee('Allotment obligated')
            ->getContent();

        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('href="'.route('paps.index').'">PAPs</a>', $html);

        // Counts drill into the filtered lists (link contract).
        $this->assertStringContainsString('href="'.e(route('activities.index', ['pap' => $this->papRod->id])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('tasks.index', ['pap' => $this->papRod->id, 'open' => 1])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('tasks.index', ['pap' => $this->papRod->id, 'overdue' => 1])).'"', $html);

        // Create task carries the PAP and the origin; Add activity the PAP.
        $this->assertStringContainsString('href="'.e(route('tasks.create', ['pap_id' => $this->papRod->id, 'from' => 'pap:'.$this->papRod->id])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('activities.create', ['pap_id' => $this->papRod->id])).'"', $html);

        // Task titles link (with the origin) for tasks the viewer can open.
        $taskUrl = route('tasks.show', ['task' => $this->overdueTask, 'from' => 'pap:'.$this->papRod->id]);
        $this->assertStringContainsString('<a href="'.e($taskUrl).'">'.e($this->overdueTask->title).'</a>', $html);

        $this->assertStringNotContainsString('pm-kicker', $html);
        $this->assertStringNotContainsString('fa-regular', $html);
    }

    public function test_staff_without_tasks_create_get_no_create_task_link_and_unopenable_tasks_are_text(): void
    {
        // A task under PAP-T-001 that Jamal neither holds nor reviews.
        $other = $this->makeTask($this->papRod, $this->supervisor, 'Pending', now()->addDays(3));

        $html = $this->actingAs($this->staff)
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->getContent();

        if (! $this->staff->hasPermissionTo('tasks.create')) {
            $this->assertStringNotContainsString(e(route('tasks.create', ['pap_id' => $this->papRod->id, 'from' => 'pap:'.$this->papRod->id])), $html);
        }

        $this->assertStringContainsString(e($other->title), $html);
        $this->assertStringNotContainsString('href="'.e(route('tasks.show', ['task' => $other, 'from' => 'pap:'.$this->papRod->id])).'"', $html);
        $this->assertStringNotContainsString(e(route('activities.create', ['pap_id' => $this->papRod->id])), $html);
    }

    /**
     * Three documents: one linked to the PAP, one to its task, one LD-owned the viewer cannot see.
     */
    public function test_linked_documents_show_pap_and_task_links_the_viewer_can_open(): void
    {
        $direct = $this->insertDocument(['document_code' => 'I-2026-11-0201', 'subject' => 'Mapping schedule from LGU']);
        $viaTask = $this->insertDocument(['document_code' => 'O-2026-11-0202', 'classification' => 'Outgoing', 'subject' => 'Mapping output transmittal']);
        $hidden = $this->insertDocument([
            'document_code' => 'I-2026-11-0203',
            'subject' => 'Legal hold memo',
            'owner_office_id' => $this->ids['odg'],
            'owner_division_id' => $this->ids['ld'],
            'holder_office_id' => $this->ids['odg'],
            'holder_division_id' => $this->ids['ld'],
            'uploaded_by' => $this->legalStaff->id,
        ]);

        DB::table('document_links')->insert([
            ['document_id' => $direct, 'related_type' => 'pap', 'related_id' => $this->papRod->id, 'created_at' => now()],
            ['document_id' => $viaTask, 'related_type' => Task::class, 'related_id' => $this->overdueTask->id, 'created_at' => now()],
            ['document_id' => $hidden, 'related_type' => 'pap', 'related_id' => $this->papRod->id, 'created_at' => now()],
        ]);

        $html = $this->actingAs($this->divisionHead)
            ->get(route('paps.show', $this->papRod))
            ->assertOk()
            ->assertSee('Linked documents')
            ->assertSee('Mapping schedule from LGU')
            ->assertSee('Mapping output transmittal')
            ->assertDontSee('Legal hold memo')
            ->getContent();

        $this->assertStringContainsString('href="'.route('documents.show', $direct).'"', $html);
        $this->assertStringContainsString('href="'.route('documents.show', $viaTask).'"', $html);
        $viaUrl = route('tasks.show', ['task' => $this->overdueTask->id, 'from' => 'pap:'.$this->papRod->id]);
        $this->assertStringContainsString('<a href="'.e($viaUrl).'" class="x-control-no__value">'.$this->overdueTask->controlNumber().'</a>', $html);
        $this->assertStringContainsString('This PAP', $html);
        // Long lists show 10 rows at a time (client paging).
        $this->assertStringContainsString('<table class="table table--compact" data-client-page="10" data-client-page-label="documents">', $html);
    }

    public function test_index_uses_design_system_filters_and_links_counts(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('paps.index', ['search' => 'Mapping']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('<a href="'.route('paps.show', $this->papRod).'">Business Tax Mapping</a>', $html);
        $this->assertStringContainsString('href="'.e(route('activities.index', ['pap' => $this->papRod->id])).'"', $html);
        $this->assertStringContainsString('href="'.e(route('tasks.index', ['pap' => $this->papRod->id])).'"', $html);
        $this->assertStringContainsString('data-modal-open="add-pap"', $html);
        $this->assertStringContainsString('<dialog id="add-pap"', $html);
        // <x-filter-bar>: Apply is a secondary button (Add PAP is the page's primary action).
        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn--secondary">.*?Apply<\/button>/s', $html);

        // LIKE wildcards are literal and an array value is ignored.
        $this->actingAs($this->divisionHead)->get(route('paps.index', ['search' => '%']))->assertOk()->assertSee('No PAPs match these filters');
        $this->actingAs($this->divisionHead)->get(route('paps.index').'?search[]=x&division_id[]=1')->assertOk()->assertSee('Business Tax Mapping');
    }

    /**
     * With every PAP removed, the empty state offers Add PAP only to users who can create PAPs.
     */
    public function test_empty_list_offers_add_pap_to_creators_only(): void
    {
        // Remove all PAPs and everything that references them.
        DB::table('budget_transactions')->delete();
        DB::table('budget_allocations')->delete();
        Task::query()->delete();
        PapActivity::query()->delete();
        Pap::query()->delete();

        $this->actingAs($this->divisionHead)
            ->get(route('paps.index'))
            ->assertOk()
            ->assertSee('No PAPs yet')
            ->assertSee('data-modal-open="add-pap"', false);

        $this->actingAs($this->staff)
            ->get(route('paps.index'))
            ->assertOk()
            ->assertSee('No PAPs yet')
            ->assertDontSee('data-modal-open="add-pap"', false);
    }

    /**
     * Validation errors reopen the Add PAP dialog with per-field messages, not a flash list.
     */
    public function test_add_pap_errors_reopen_the_dialog_with_inline_messages(): void
    {
        $this->actingAs($this->divisionHead)
            ->from(route('paps.index'))
            ->post(route('paps.store'), ['pap_code' => '', 'name' => ''])
            ->assertRedirect(route('paps.index'));

        $html = $this->actingAs($this->divisionHead)->get(route('paps.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<dialog id="add-pap"[^>]*data-open-on-load/s', $html);
        $this->assertStringContainsString('id="new-name-error"', $html);
        $this->assertStringNotContainsString('x-flash__list', $html);
    }

    public function test_edit_page_breadcrumbs(): void
    {
        $html = $this->actingAs($this->divisionHead)
            ->get(route('paps.edit', $this->papRod))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('href="'.route('paps.show', $this->papRod).'">PAP-T-001</a>', $html);
        $this->assertStringContainsString('<span aria-current="page">Edit</span>', $html);
        $this->assertStringContainsString('<a href="'.route('paps.show', $this->papRod).'" class="btn btn--secondary">Cancel</a>', $html);
    }

    /**
     * The PAP list header and the PAP accomplishment report write "PAPs", never "PAPS".
     */
    public function test_index_header_counts_paps_in_plain_case_without_repeating_the_topbar(): void
    {
        $html = $this->actingAs($this->admin)->get(route('paps.index'))->assertOk()->getContent();
        $total = Pap::count();

        $this->assertGreaterThan(1, $total);
        $this->assertStringContainsString('<strong>'.$total.'</strong> PAPs', $html);
        $this->assertStringNotContainsString('PAPS', $html);
        $this->assertStringContainsString('PAPs you can see', $html);
        $this->assertStringNotContainsString('Programs, Activities and Projects you can see', $html);

        $report = $this->actingAs($this->admin)->get(route('reports.generate', ['type' => 'pap-accomplishment']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/Total, \d+ PAPs?</', $report);
        $this->assertStringNotContainsString('PAPS', $report);
    }
}
